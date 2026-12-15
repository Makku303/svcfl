<?php

namespace Tests\Feature\Modules\Operations;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\Package;
use App\Modules\IdentityAccess\Enums\AccountStatus;
use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Models\AuditEvent;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\Operations\Models\LegacyImportRecord;
use App\Modules\Operations\Services\ImportLegacyRecordsService;
use App\Modules\Operations\Services\LegacyRollbackService;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\PatientRegistry\Models\Patient;
use App\Modules\Results\Enums\ResultStatus;
use App\Modules\Results\Models\Result;
use App\Modules\Visits\Models\Visit;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * B3-T3: guarded rollback of migrated legacy records.
 *
 * Tests import representative rows via the B3-T2 importer, then
 * assert dry-run purity, child-first deletion, rolled_back marking,
 * guard blocking (payments, progress, dependents), and audit
 * emission.
 */
class LegacyRollbackTest extends TestCase
{
    use RefreshDatabase;

    protected ImportLegacyRecordsService $importer;

    protected LegacyRollbackService $service;

    protected User $actor;

    protected string $legacyDatabasePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->importer = app(ImportLegacyRecordsService::class);
        $this->service = app(LegacyRollbackService::class);

        $role = Role::query()->where('name', 'administrator')->firstOrFail();
        $this->actor = User::factory()->create([
            'role_id' => $role->id,
            'account_status' => AccountStatus::Active,
        ]);

        $this->legacyDatabasePath = tempnam(sys_get_temp_dir(), 'legacy_rollback_test_').'.sqlite';
        @unlink($this->legacyDatabasePath);
        touch($this->legacyDatabasePath);

        Config::set('database.connections.legacy', [
            'driver' => 'sqlite',
            'database' => $this->legacyDatabasePath,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        DB::purge('legacy');

        $this->createLegacySchema();
    }

    protected function tearDown(): void
    {
        DB::disconnect('legacy');
        @unlink($this->legacyDatabasePath);

        parent::tearDown();
    }

    protected function createLegacySchema(): void
    {
        $legacy = DB::connection('legacy');

        $legacy->getSchemaBuilder()->create('packages', function (Blueprint $table) {
            $table->increments('id');
            $table->string('packageName');
        });

        $legacy->getSchemaBuilder()->create('individualtest', function (Blueprint $table) {
            $table->increments('id');
            $table->string('individualTest');
            $table->unsignedInteger('packageId')->nullable();
        });

        $legacy->getSchemaBuilder()->create('diagnostics', function (Blueprint $table) {
            $table->id();
            $table->string('key')->nullable();
            $table->string('name')->nullable();
            $table->string('age')->nullable();
            $table->string('gender')->nullable();
            $table->string('contact')->nullable();
            $table->string('address')->nullable();
            $table->string('email')->nullable();
            $table->string('reqphysician')->nullable();
            $table->string('package1')->nullable();
            $table->string('package2')->nullable();
            $table->string('package3')->nullable();
            $table->string('package4')->nullable();
            $table->string('individualTest1')->nullable();
            $table->string('individualTest2')->nullable();
            $table->string('individualTest3')->nullable();
            $table->string('individualTest4')->nullable();
            $table->string('individualTest5')->nullable();
            $table->string('individualTest6')->nullable();
            $table->string('individualTest7')->nullable();
            $table->string('firstName')->nullable();
            $table->string('lastName')->nullable();
            $table->string('houseBuildingNo')->nullable();
            $table->string('streetName')->nullable();
            $table->string('barangaySubdivision')->nullable();
            $table->string('cityMunicipality')->nullable();
            $table->string('region')->nullable();
            $table->string('zipCode', 20)->nullable();
            $table->timestamps();
        });

        $legacy->getSchemaBuilder()->create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('role')->default('client');
            $table->timestamps();
        });
    }

    protected function legacyInsert(string $table, array $row): int
    {
        return (int) DB::connection('legacy')->table($table)->insertGetId($row);
    }

    protected function seedCatalog(): void
    {
        $this->legacyInsert('packages', ['id' => 1, 'packageName' => 'Basic Panel']);
        $this->legacyInsert('individualtest', ['id' => 1, 'individualTest' => 'CBC', 'packageId' => 1]);
        $this->legacyInsert('individualtest', ['id' => 2, 'individualTest' => 'Blood Typing', 'packageId' => null]);
    }

    protected function diagnosticsRow(array $overrides = []): array
    {
        return array_merge([
            'key' => '11111111-1111-4111-8111-111111111111',
            'firstName' => 'Juan',
            'lastName' => 'Dela Cruz',
            'name' => 'Juan Dela Cruz',
            'age' => '34',
            'gender' => 'Male',
            'contact' => '09171234567',
            'houseBuildingNo' => '123',
            'streetName' => 'Rizal St',
            'barangaySubdivision' => 'Poblacion',
            'cityMunicipality' => 'Makati',
            'region' => 'NCR',
            'zipCode' => '1200',
            'address' => '123 Rizal St, Poblacion, Makati, NCR, 1200',
            'email' => 'Juan@Example.com',
            'reqphysician' => 'Dr. Santos',
            'package1' => 'Basic Panel',
            'package2' => '',
            'package3' => '',
            'package4' => '',
            'individualTest1' => 'Blood Typing',
            'individualTest2' => '',
            'individualTest3' => '',
            'individualTest4' => '',
            'individualTest5' => '',
            'individualTest6' => '',
            'individualTest7' => '',
            'created_at' => '2024-07-05 10:00:00',
            'updated_at' => '2024-07-05 10:00:00',
        ], $overrides);
    }

    public function test_dry_run_lists_plan_without_deleting(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('diagnostics', $this->diagnosticsRow());

        $this->importer->import($this->actor);

        $result = $this->service->rollback($this->actor, true);

        $this->assertTrue($result['dry_run']);
        $this->assertNotEmpty($result['planned']);
        $this->assertSame([], $result['blocked']);
        $this->assertSame(1, Patient::query()->count());
        $this->assertSame(1, Visit::query()->count());
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(0, AuditEvent::query()->where('action', AuditAction::LegacyImportRolledBack->value)->count());
    }

    public function test_real_rollback_deletes_child_first_and_marks_records(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('diagnostics', $this->diagnosticsRow());

        $this->importer->import($this->actor);

        $result = $this->service->rollback($this->actor);

        $this->assertFalse($result['dry_run']);
        $this->assertSame(1, $result['deleted']['patients']);
        $this->assertSame(1, $result['deleted']['visits']);
        $this->assertSame(1, $result['deleted']['orders']);
        $this->assertSame(2, $result['deleted']['ordered_examinations']);
        $this->assertSame(1, $result['deleted']['packages']);
        $this->assertSame(2, $result['deleted']['examinations']);

        $this->assertSame(0, Patient::query()->count());
        $this->assertSame(0, Visit::query()->count());
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, OrderedExamination::query()->count());
        $this->assertSame(0, Package::query()->count());
        $this->assertSame(0, Examination::query()->count());

        $rolledBack = LegacyImportRecord::query()
            ->where('status', 'rolled_back')
            ->count();
        $this->assertSame(4, $rolledBack);

        $event = AuditEvent::query()
            ->where('action', AuditAction::LegacyImportRolledBack->value)
            ->sole();
        $this->assertSame($this->actor->id, $event->actor_id);
        $this->assertArrayNotHasKey('email', $event->details);
    }

    public function test_rollback_is_blocked_by_payments_and_progress(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('diagnostics', $this->diagnosticsRow());

        $this->importer->import($this->actor);

        $order = Order::query()->sole();
        $order->payments()->create([
            'amount' => '100.00',
            'method' => 'cash',
            'received_by' => $this->actor->id,
            'received_at' => now(),
            'status' => 'posted',
        ]);

        $result = $this->service->rollback($this->actor);

        $this->assertNotEmpty($result['blocked']);
        $codes = collect($result['blocked'])->flatMap(fn (array $b) => array_column($b['guards'], 'code'))->all();
        $this->assertContains('has_payments', $codes);
        $this->assertSame(1, Patient::query()->count());
        $this->assertSame(1, Order::query()->count());
    }

    public function test_rollback_is_blocked_by_results(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('diagnostics', $this->diagnosticsRow());

        $this->importer->import($this->actor);

        $workItem = OrderedExamination::query()->firstOrFail();
        Result::factory()->create([
            'ordered_examination_id' => $workItem->id,
            'status' => ResultStatus::Draft,
            'entered_by' => $this->actor->id,
        ]);

        $result = $this->service->rollback($this->actor);

        $codes = collect($result['blocked'])->flatMap(fn (array $b) => array_column($b['guards'], 'code'))->all();
        $this->assertContains('has_results', $codes);
        $this->assertSame(1, Result::query()->count());
        $this->assertSame(1, Patient::query()->count());
    }

    public function test_command_runs_dry_run_and_real_rollback(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('diagnostics', $this->diagnosticsRow());

        $this->importer->import($this->actor);

        $this->assertSame(0, Artisan::call('legacy:rollback', [
            '--actor' => $this->actor->id,
            '--dry-run' => true,
        ]));
        $this->assertSame(1, Patient::query()->count());

        $this->assertSame(0, Artisan::call('legacy:rollback', ['--actor' => $this->actor->id]));
        $this->assertSame(0, Patient::query()->count());

        $this->assertSame(1, Artisan::call('legacy:rollback', []));
        $this->assertSame(1, Artisan::call('legacy:rollback', ['--actor' => 999999]));
    }
}
