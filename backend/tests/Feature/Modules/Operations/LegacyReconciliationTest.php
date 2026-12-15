<?php

namespace Tests\Feature\Modules\Operations;

use App\Modules\IdentityAccess\Enums\AccountStatus;
use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Models\AuditEvent;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\Operations\Models\LegacyReconciliationRun;
use App\Modules\Operations\Services\ImportLegacyRecordsService;
use App\Modules\Operations\Services\ReconcileLegacyImportService;
use App\Modules\PatientRegistry\Models\Patient;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * B3-T3: legacy reconciliation.
 *
 * The legacy source is a throwaway SQLite database with the legacy
 * snapshot's schema. Tests import representative rows via the B3-T2
 * importer, then assert reconciliation counts, verdicts, exception
 * listing, drift detection, duplicate-candidate reporting, sign-off,
 * and audit emission.
 */
class LegacyReconciliationTest extends TestCase
{
    use RefreshDatabase;

    protected ImportLegacyRecordsService $importer;

    protected ReconcileLegacyImportService $service;

    protected User $actor;

    protected string $legacyDatabasePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->importer = app(ImportLegacyRecordsService::class);
        $this->service = app(ReconcileLegacyImportService::class);

        $role = Role::query()->where('name', 'administrator')->firstOrFail();
        $this->actor = User::factory()->create([
            'role_id' => $role->id,
            'account_status' => AccountStatus::Active,
        ]);

        $this->legacyDatabasePath = tempnam(sys_get_temp_dir(), 'legacy_reconcile_test_').'.sqlite';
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

    public function test_clean_import_reconciles_with_zero_differences(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('diagnostics', $this->diagnosticsRow());

        $this->importer->import($this->actor);
        $report = $this->service->reconcile($this->actor);

        $this->assertSame(ReconcileLegacyImportService::VERDICT_RECONCILED, $report['verdict']);
        $this->assertSame([], $report['unexplained_differences']);
        $this->assertSame([], $report['exceptions']);
        $this->assertSame(1, $report['sources']['diagnostics']['source']);
        $this->assertSame(1, $report['sources']['diagnostics']['target']);
        $this->assertSame(1, $report['sources']['packages']['source']);
        $this->assertSame(1, $report['sources']['packages']['target']);
        $this->assertSame(2, $report['sources']['examinations']['source']);
        $this->assertSame(2, $report['sources']['examinations']['target']);
        $this->assertSame(1, $report['migrated_totals']['patients']);
        $this->assertSame(1, $report['migrated_totals']['visits']);
        $this->assertSame(1, $report['migrated_totals']['orders']);
        $this->assertSame(2, $report['migrated_totals']['ordered_examinations']);

        $run = LegacyReconciliationRun::query()->sole();
        $this->assertSame('completed', $run->status);
        $this->assertSame(ReconcileLegacyImportService::VERDICT_RECONCILED, $run->verdict);
        $this->assertSame(0, $run->exception_count);

        $event = AuditEvent::query()
            ->where('action', AuditAction::LegacyReconciliationCompleted->value)
            ->sole();
        $this->assertSame($this->actor->id, $event->actor_id);
        $this->assertArrayNotHasKey('email', $event->details);
    }

    public function test_pending_exceptions_block_reconciled_verdict_until_signed_off(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('diagnostics', $this->diagnosticsRow([
            'individualTest1' => 'Mystery Test',
        ]));

        $this->importer->import($this->actor);
        $report = $this->service->reconcile($this->actor);

        $this->assertSame(ReconcileLegacyImportService::VERDICT_EXCEPTIONS_PENDING, $report['verdict']);
        $this->assertCount(1, $report['exceptions']);
        $this->assertSame('imported_with_exceptions', $report['exceptions'][0]['status']);
        $this->assertSame('unresolved_examination', $report['exceptions'][0]['exceptions'][0]['code']);

        $run = LegacyReconciliationRun::query()->sole();
        $result = $this->service->signOff($this->actor, $run, 'Catalog gap accepted; follow-up owned by operations.');

        $this->assertSame($this->actor->id, $result['signed_off_by']);
        $this->assertFalse($result['dual_sign_off_complete']);
        $run->refresh();
        $this->assertSame($this->actor->id, $run->signed_off_by);
        $this->assertNotNull($run->signed_off_at);
        $this->assertSame('Catalog gap accepted; follow-up owned by operations.', $run->sign_off_notes);
        $this->assertFalse($run->hasDualSignOff());

        // Same actor cannot provide the second sign-off (dual sign-off).
        try {
            $this->service->signOff($this->actor, $run);
            $this->fail('Expected InvalidArgumentException for same-actor second sign-off.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('second, different', $exception->getMessage());
        }

        $role = Role::query()->where('name', 'administrator')->firstOrFail();
        $secondActor = User::factory()->create([
            'role_id' => $role->id,
            'account_status' => AccountStatus::Active,
        ]);

        $result = $this->service->signOff($secondActor, $run);
        $this->assertTrue($result['dual_sign_off_complete']);
        $run->refresh();
        $this->assertTrue($run->hasDualSignOff());
        $this->assertSame($secondActor->id, $run->second_signed_off_by);

        $events = AuditEvent::query()
            ->where('action', AuditAction::LegacyReconciliationSignedOff->value)
            ->orderBy('id')
            ->get();
        $this->assertCount(2, $events);
        $this->assertSame($this->actor->id, $events[0]->actor_id);
        $this->assertSame('first', $events[0]->details['sign_off_stage']);
        $this->assertSame($secondActor->id, $events[1]->actor_id);
        $this->assertSame('second', $events[1]->details['sign_off_stage']);
        $this->assertTrue($events[1]->details['dual_sign_off_complete']);

        try {
            $this->service->signOff($secondActor, $run);
            $this->fail('Expected InvalidArgumentException for a double sign-off.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('already been signed off', $exception->getMessage());
        }
    }

    public function test_count_mismatch_is_reported_as_unexplained_difference(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('diagnostics', $this->diagnosticsRow());

        $this->importer->import($this->actor);

        // A source row added after import has no migrated counterpart.
        $this->legacyInsert('diagnostics', $this->diagnosticsRow([
            'key' => '22222222-2222-4222-8222-222222222222',
            'email' => 'maria@example.com',
        ]));

        $report = $this->service->reconcile($this->actor);

        $this->assertSame(ReconcileLegacyImportService::VERDICT_EXCEPTIONS_PENDING, $report['verdict']);
        $this->assertNotEmpty($report['unexplained_differences']);
        $this->assertSame('count_mismatch', $report['unexplained_differences'][0]['code']);
        $this->assertSame('diagnostics', $report['unexplained_differences'][0]['field']);
    }

    public function test_source_drift_is_detected_without_editing_migrated_records(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('diagnostics', $this->diagnosticsRow());

        $this->importer->import($this->actor);

        DB::connection('legacy')->table('diagnostics')
            ->where('key', '11111111-1111-4111-8111-111111111111')
            ->update(['reqphysician' => 'Dr. Changed']);

        $report = $this->service->reconcile($this->actor);

        $this->assertCount(1, $report['source_drift']);
        $this->assertSame('source_row_changed', $report['source_drift'][0]['code']);
        $this->assertSame(1, Patient::query()->count());
    }

    public function test_duplicate_patient_candidates_are_reported_not_merged(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('diagnostics', $this->diagnosticsRow());
        $this->legacyInsert('diagnostics', $this->diagnosticsRow([
            'key' => '22222222-2222-4222-8222-222222222222',
        ]));

        $this->importer->import($this->actor);
        $report = $this->service->reconcile($this->actor);

        $this->assertNotEmpty($report['duplicate_candidates']);
        $matches = array_column($report['duplicate_candidates'], 'match');
        $this->assertContains('email', $matches);
        $this->assertSame(2, Patient::query()->count());
    }

    public function test_dry_run_writes_only_the_run_row_and_real_run_requires_actor(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('diagnostics', $this->diagnosticsRow());

        $this->importer->import($this->actor);

        $report = $this->service->reconcile(null, true);

        $this->assertTrue($report['dry_run']);
        $this->assertSame(1, Patient::query()->count());

        $run = LegacyReconciliationRun::query()->sole();
        $this->assertTrue($run->dry_run);
        $this->assertNull($run->actor_id);

        try {
            $this->service->reconcile(null);
            $this->fail('Expected InvalidArgumentException for a missing actor.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('--actor', $exception->getMessage());
        }
    }

    public function test_command_reconciles_and_signs_off(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('diagnostics', $this->diagnosticsRow([
            'individualTest1' => 'Mystery Test',
        ]));

        $this->importer->import($this->actor);

        $this->assertSame(0, Artisan::call('legacy:reconcile', ['--actor' => $this->actor->id]));

        $run = LegacyReconciliationRun::query()->sole();
        $this->assertSame(ReconcileLegacyImportService::VERDICT_EXCEPTIONS_PENDING, $run->verdict);

        $this->assertSame(0, Artisan::call('legacy:reconcile', [
            '--sign-off' => $run->id,
            '--actor' => $this->actor->id,
            '--notes' => 'Accepted for cutover.',
        ]));

        $run->refresh();
        $this->assertSame($this->actor->id, $run->signed_off_by);
        $this->assertFalse($run->hasDualSignOff());

        $role = Role::query()->where('name', 'administrator')->firstOrFail();
        $secondActor = User::factory()->create([
            'role_id' => $role->id,
            'account_status' => AccountStatus::Active,
        ]);

        $this->assertSame(0, Artisan::call('legacy:reconcile', [
            '--sign-off' => $run->id,
            '--actor' => $secondActor->id,
        ]));

        $run->refresh();
        $this->assertTrue($run->hasDualSignOff());

        $this->assertSame(1, Artisan::call('legacy:reconcile', ['--actor' => 999999]));
    }
}
