<?php

namespace Tests\Feature\Modules\Operations;

use App\Modules\IdentityAccess\Enums\AccountStatus;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\Operations\Models\LegacyReconciliationRun;
use App\Modules\Operations\Services\ImportLegacyRecordsService;
use App\Modules\Operations\Services\LegacyCutoverCheckService;
use App\Modules\Operations\Services\ReconcileLegacyImportService;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Results\Enums\ResultStatus;
use App\Modules\Results\Models\Result;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * B3-T3: cutover readiness gates.
 *
 * Tests import representative rows via the B3-T2 importer, reconcile
 * via B3-T3, then assert each gate: reconciliation verdict/sign-off,
 * pending exceptions, legacy result bypass, and retired legacy
 * routes. The check is read-only and fails explicitly.
 */
class LegacyCutoverCheckTest extends TestCase
{
    use RefreshDatabase;

    protected ImportLegacyRecordsService $importer;

    protected ReconcileLegacyImportService $reconciler;

    protected LegacyCutoverCheckService $service;

    protected User $actor;

    protected User $otherActor;

    protected string $legacyDatabasePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->importer = app(ImportLegacyRecordsService::class);
        $this->reconciler = app(ReconcileLegacyImportService::class);
        $this->service = app(LegacyCutoverCheckService::class);

        $role = Role::query()->where('name', 'administrator')->firstOrFail();
        $this->actor = User::factory()->create([
            'role_id' => $role->id,
            'account_status' => AccountStatus::Active,
        ]);
        $this->otherActor = User::factory()->create([
            'role_id' => $role->id,
            'account_status' => AccountStatus::Active,
        ]);

        $this->legacyDatabasePath = tempnam(sys_get_temp_dir(), 'legacy_cutover_test_').'.sqlite';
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

    public function test_clean_cutover_passes_all_gates(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('diagnostics', $this->diagnosticsRow());

        $this->importer->import($this->actor);
        $this->reconciler->reconcile($this->actor);

        $result = $this->service->check($this->actor);

        $this->assertTrue($result['ready']);
        $this->assertTrue($result['gates']['reconciliation']['passed']);
        $this->assertTrue($result['gates']['pending_exceptions']['passed']);
        $this->assertTrue($result['gates']['legacy_result_bypass']['passed']);
        $this->assertTrue($result['gates']['legacy_routes_retired']['passed']);
    }

    public function test_missing_reconciliation_fails_the_gate(): void
    {
        $result = $this->service->check($this->actor);

        $this->assertFalse($result['ready']);
        $this->assertFalse($result['gates']['reconciliation']['passed']);
        $this->assertNull($result['gates']['reconciliation']['run_id']);
    }

    public function test_unsigned_exceptions_fail_until_signed_off(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('diagnostics', $this->diagnosticsRow([
            'individualTest1' => 'Mystery Test',
        ]));

        $this->importer->import($this->actor);
        $this->reconciler->reconcile($this->actor);

        $result = $this->service->check($this->actor);

        $this->assertFalse($result['ready']);
        $this->assertFalse($result['gates']['reconciliation']['passed']);
        $this->assertFalse($result['gates']['pending_exceptions']['passed']);

        $run = LegacyReconciliationRun::query()->sole();
        $this->reconciler->signOff($this->actor, $run, 'Accepted for cutover.');

        // Dual sign-off (2026-12-15 standard): one sign-off is not enough.
        $result = $this->service->check($this->actor);
        $this->assertFalse($result['ready']);
        $this->assertFalse($result['gates']['reconciliation']['passed']);

        $this->reconciler->signOff($this->otherActor, $run);

        $result = $this->service->check($this->actor);

        $this->assertTrue($result['ready']);
        $this->assertTrue($result['gates']['reconciliation']['passed']);
        $this->assertTrue($result['gates']['pending_exceptions']['passed']);
    }

    public function test_legacy_result_bypass_is_detected(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('diagnostics', $this->diagnosticsRow());

        $this->importer->import($this->actor);
        $this->reconciler->reconcile($this->actor);

        $workItem = OrderedExamination::query()->firstOrFail();

        // Released legacy result with no authorization: bypass.
        Result::factory()->create([
            'ordered_examination_id' => $workItem->id,
            'status' => ResultStatus::Released,
            'entry_source' => 'legacy_import',
            'entered_by' => $this->actor->id,
            'authorized_by' => null,
            'authorized_at' => null,
        ]);

        $result = $this->service->check($this->actor);

        $this->assertFalse($result['ready']);
        $this->assertFalse($result['gates']['legacy_result_bypass']['passed']);
        $this->assertSame(1, $result['gates']['legacy_result_bypass']['violations']);

        // Self-authorized legacy result: also a bypass (A1-D06).
        $workItem2 = OrderedExamination::query()->where('id', '!=', $workItem->id)->firstOrFail();
        Result::factory()->create([
            'ordered_examination_id' => $workItem2->id,
            'status' => ResultStatus::Authorized,
            'entry_source' => 'legacy_import',
            'entered_by' => $this->actor->id,
            'authorized_by' => $this->actor->id,
            'authorized_at' => now(),
        ]);

        $result = $this->service->check($this->actor);

        $this->assertSame(2, $result['gates']['legacy_result_bypass']['violations']);
    }

    public function test_properly_authorized_legacy_result_passes(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('diagnostics', $this->diagnosticsRow());

        $this->importer->import($this->actor);
        $this->reconciler->reconcile($this->actor);

        $workItem = OrderedExamination::query()->firstOrFail();
        Result::factory()->create([
            'ordered_examination_id' => $workItem->id,
            'status' => ResultStatus::Released,
            'entry_source' => 'legacy_import',
            'entered_by' => $this->actor->id,
            'authorized_by' => $this->otherActor->id,
            'authorized_at' => now(),
        ]);

        $result = $this->service->check($this->actor);

        $this->assertTrue($result['gates']['legacy_result_bypass']['passed']);
        $this->assertTrue($result['ready']);
    }

    public function test_retired_legacy_route_registration_fails_the_gate(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('diagnostics', $this->diagnosticsRow());

        $this->importer->import($this->actor);
        $this->reconciler->reconcile($this->actor);

        Route::post('/diagnostics/bloodtype', fn () => response()->json(['ok' => true]))
            ->name('results');

        $result = $this->service->check($this->actor);

        $this->assertFalse($result['ready']);
        $this->assertFalse($result['gates']['legacy_routes_retired']['passed']);
        $this->assertNotEmpty($result['gates']['legacy_routes_retired']['found']);
    }

    public function test_command_exit_codes_reflect_readiness(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('diagnostics', $this->diagnosticsRow());

        $this->importer->import($this->actor);

        // No reconciliation yet: must fail.
        $this->assertSame(1, Artisan::call('legacy:cutover-check', ['--actor' => $this->actor->id]));

        $this->reconciler->reconcile($this->actor);

        $this->assertSame(0, Artisan::call('legacy:cutover-check', ['--actor' => $this->actor->id]));
        $this->assertSame(1, Artisan::call('legacy:cutover-check', ['--actor' => 999999]));
    }
}
