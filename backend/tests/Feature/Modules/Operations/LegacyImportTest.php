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
use App\Modules\Operations\Models\LegacyImportRun;
use App\Modules\Operations\Services\ImportLegacyRecordsService;
use App\Modules\Orders\Enums\OrderedExaminationStatus;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\PatientRegistry\Models\Patient;
use App\Modules\Visits\Enums\VisitStatus;
use App\Modules\Visits\Models\Visit;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * B3-T2: legacy record mapping and import.
 *
 * The legacy source is a throwaway SQLite database with the legacy
 * snapshot's schema (diagnostics/packages/individualtest/users plus
 * an optional results table). Tests assert the documented mapping,
 * dry-run purity, exception reporting, idempotent reruns, additive
 * retry, and audit emission.
 */
class LegacyImportTest extends TestCase
{
    use RefreshDatabase;

    protected ImportLegacyRecordsService $service;

    protected User $actor;

    protected string $legacyDatabasePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->service = app(ImportLegacyRecordsService::class);

        $role = Role::query()->where('name', 'administrator')->firstOrFail();
        $this->actor = User::factory()->create([
            'role_id' => $role->id,
            'account_status' => AccountStatus::Active,
        ]);

        $this->legacyDatabasePath = tempnam(sys_get_temp_dir(), 'legacy_import_test_').'.sqlite';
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
        $this->legacyInsert('packages', ['id' => 2, 'packageName' => 'Empty Panel']);
        $this->legacyInsert('individualtest', ['id' => 1, 'individualTest' => 'CBC', 'packageId' => 1]);
        $this->legacyInsert('individualtest', ['id' => 2, 'individualTest' => 'Urinalysis', 'packageId' => 1]);
        $this->legacyInsert('individualtest', ['id' => 3, 'individualTest' => 'Blood Typing', 'packageId' => null]);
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

    public function test_import_maps_a_diagnostics_row_to_patient_visit_order_and_work_items(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('diagnostics', $this->diagnosticsRow());

        $summary = $this->service->import($this->actor);

        $this->assertSame(1, $summary['diagnostics']['imported']);
        $this->assertSame([], $summary['exceptions']);

        $patient = Patient::query()->sole();
        $this->assertSame('Juan', $patient->first_name);
        $this->assertSame('Dela Cruz', $patient->last_name);
        $this->assertNull($patient->date_of_birth);
        $this->assertSame('Male', $patient->sex);
        $this->assertSame('09171234567', $patient->contact_phone);
        $this->assertSame('juan@example.com', $patient->email);
        $this->assertSame('123, Rizal St, Poblacion, Makati, NCR, 1200', $patient->address);

        $visit = Visit::query()->sole();
        $this->assertSame($patient->id, $visit->patient_id);
        $this->assertSame('LEGACY-VISIT-1', $visit->visit_number);
        $this->assertSame(VisitStatus::CheckedIn, $visit->status);
        $this->assertSame($this->actor->id, $visit->registered_by);
        $this->assertSame('2024-07-05 10:00:00', $visit->checked_in_at->format('Y-m-d H:i:s'));

        $order = Order::query()->sole();
        $this->assertSame($visit->id, $order->visit_id);
        $this->assertSame('LEGACY-ORD-1', $order->order_number);
        $this->assertSame('legacy_import', $order->source);
        $this->assertSame(OrderStatus::Placed, $order->status);
        $this->assertSame($this->actor->id, $order->ordered_by);

        $this->assertSame(2, $order->orderItems()->count());
        $this->assertSame(3, OrderedExamination::query()->count());

        $packageItem = $order->orderItems()->where('line_type', 'package')->sole();
        $this->assertSame('Basic Panel', $packageItem->description_snapshot);
        $this->assertSame('0.00', (string) $packageItem->unit_price_snapshot);
        $this->assertSame(2, $packageItem->orderedExaminations()->count());

        $examItem = $order->orderItems()->where('line_type', 'examination')->sole();
        $this->assertSame('Blood Typing', $examItem->description_snapshot);
        $this->assertSame(1, $examItem->orderedExaminations()->count());
        $this->assertSame(OrderedExaminationStatus::Pending, $examItem->orderedExaminations()->sole()->status);

        $record = LegacyImportRecord::query()
            ->where('source_table', 'diagnostics')
            ->where('source_key', '11111111-1111-4111-8111-111111111111')
            ->sole();
        $this->assertSame(ImportLegacyRecordsService::STATUS_IMPORTED, $record->status);
        $this->assertSame($patient->id, $record->patient_id);
        $this->assertSame($visit->id, $record->visit_id);
        $this->assertSame($order->id, $record->order_id);
        $this->assertSame('Dr. Santos', $record->source_snapshot['reqphysician']);
        $this->assertSame('34', $record->source_snapshot['age']);

        $this->assertSame(2, Package::query()->count());
        $this->assertSame(3, Examination::query()->count());
        $this->assertDatabaseHas('packages', ['code' => 'LEGACY-PKG-1', 'name' => 'Basic Panel']);
        $this->assertDatabaseHas('examinations', ['code' => 'LEGACY-EXAM-3', 'name' => 'Blood Typing']);
        $this->assertSame(2, DB::table('package_items')->count());
    }

    public function test_dry_run_reports_exceptions_without_writing_target_records(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('packages', ['id' => 3, 'packageName' => 'Basic Panel']);
        $this->legacyInsert('diagnostics', $this->diagnosticsRow([
            'package1' => 'Empty Panel',
            'individualTest1' => 'Nonexistent Test',
        ]));

        DB::connection('legacy')->getSchemaBuilder()->create('results', function (Blueprint $table) {
            $table->id();
            $table->string('patientNo')->nullable();
        });
        $this->legacyInsert('results', ['patientNo' => '1']);

        $summary = $this->service->import(null, true);

        $this->assertTrue($summary['dry_run']);
        $this->assertSame(1, $summary['legacy_results_count']);

        $codes = array_column($summary['exceptions'], 'code');
        $this->assertContains('duplicate_catalog_name', $codes);
        $this->assertContains('unresolved_examination', $codes);
        $this->assertContains('package_without_components', $codes);
        $this->assertContains('unsupported_results_table', $codes);

        $this->assertSame(0, Patient::query()->count());
        $this->assertSame(0, Visit::query()->count());
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, Package::query()->count());
        $this->assertSame(0, Examination::query()->count());
        $this->assertSame(0, LegacyImportRecord::query()->count());

        $run = LegacyImportRun::query()->sole();
        $this->assertTrue($run->dry_run);
        $this->assertSame('completed', $run->status);
        $this->assertSame(1, $run->legacy_results_count);
    }

    public function test_rerunning_the_import_does_not_duplicate_migrated_records(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('diagnostics', $this->diagnosticsRow());

        $first = $this->service->import($this->actor);
        $second = $this->service->import($this->actor);

        $this->assertSame(1, $first['diagnostics']['imported']);
        $this->assertSame(0, $second['diagnostics']['imported']);
        $this->assertSame(1, $second['diagnostics']['skipped']);
        $this->assertSame(2, $second['packages']['skipped']);
        $this->assertSame(3, $second['examinations']['skipped']);

        $this->assertSame(1, Patient::query()->count());
        $this->assertSame(1, Visit::query()->count());
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(2, Package::query()->count());
        $this->assertSame(3, Examination::query()->count());
        $this->assertSame(3, OrderedExamination::query()->count());
        $this->assertSame(2, LegacyImportRun::query()->count());
    }

    public function test_exception_rows_are_retried_additively_after_catalog_fix(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('diagnostics', $this->diagnosticsRow([
            'package1' => '',
            'individualTest1' => 'Mystery Test',
        ]));

        $first = $this->service->import($this->actor);

        $this->assertSame(0, $first['diagnostics']['imported']);
        $this->assertSame(1, $first['diagnostics']['exceptions']);
        $this->assertSame(1, Patient::query()->count());
        $this->assertSame(0, OrderedExamination::query()->count());

        $record = LegacyImportRecord::query()->where('source_table', 'diagnostics')->sole();
        $this->assertSame(ImportLegacyRecordsService::STATUS_IMPORTED_WITH_EXCEPTIONS, $record->status);
        $this->assertSame('unresolved_examination', $record->exceptions[0]['code']);

        $this->legacyInsert('individualtest', ['id' => 4, 'individualTest' => 'Mystery Test', 'packageId' => null]);

        $second = $this->service->import($this->actor);

        $this->assertSame(1, $second['diagnostics']['imported']);
        $this->assertSame(1, Patient::query()->count());
        $this->assertSame(1, Visit::query()->count());
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(1, OrderedExamination::query()->count());

        $record->refresh();
        $this->assertSame(ImportLegacyRecordsService::STATUS_IMPORTED, $record->status);
        $this->assertNull($record->exceptions);
    }

    public function test_unresolved_and_duplicate_selections_are_reported_not_guessed(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('diagnostics', $this->diagnosticsRow([
            'package1' => 'Unknown Package',
            'individualTest1' => 'CBC',
            'individualTest2' => 'CBC',
        ]));

        $summary = $this->service->import($this->actor);

        $codes = array_column($summary['exceptions'], 'code');
        $this->assertContains('unresolved_package', $codes);
        $this->assertContains('duplicate_selection', $codes);

        $this->assertSame(1, OrderedExamination::query()->count());
        $this->assertSame(1, Order::query()->sole()->orderItems()->count());
    }

    public function test_rows_with_missing_key_or_invalid_email_are_rejected_without_partial_writes(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('diagnostics', $this->diagnosticsRow(['key' => '']));
        $this->legacyInsert('diagnostics', $this->diagnosticsRow([
            'key' => '22222222-2222-4222-8222-222222222222',
            'email' => 'not-an-email',
        ]));

        $summary = $this->service->import($this->actor);

        $codes = array_column($summary['exceptions'], 'code');
        $this->assertContains('missing_source_key', $codes);
        $this->assertContains('invalid_email', $codes);

        $this->assertSame(0, Patient::query()->count());
        $this->assertSame(0, Visit::query()->count());
        $this->assertSame(0, Order::query()->count());

        $record = LegacyImportRecord::query()
            ->where('source_key', '22222222-2222-4222-8222-222222222222')
            ->sole();
        $this->assertSame(ImportLegacyRecordsService::STATUS_FAILED, $record->status);
        $this->assertNull($record->patient_id);
    }

    public function test_real_import_requires_an_active_actor_and_emits_an_audit_event(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('diagnostics', $this->diagnosticsRow());

        try {
            $this->service->import(null);
            $this->fail('Expected InvalidArgumentException for a missing actor.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('--actor', $exception->getMessage());
        }

        $inactive = User::factory()->create([
            'role_id' => Role::query()->where('name', 'administrator')->firstOrFail()->id,
            'account_status' => AccountStatus::Deactivated,
        ]);

        try {
            $this->service->import($inactive);
            $this->fail('Expected InvalidArgumentException for an inactive actor.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('active staff account', $exception->getMessage());
        }

        $this->assertSame(0, Patient::query()->count());

        $this->service->import($this->actor);

        $event = AuditEvent::query()
            ->where('action', AuditAction::LegacyImportCompleted->value)
            ->sole();
        $this->assertSame($this->actor->id, $event->actor_id);
        $this->assertSame(LegacyImportRun::class, $event->entity_type);
        $this->assertSame(1, $event->details['diagnostics_imported']);
        $this->assertArrayNotHasKey('email', $event->details);
    }

    public function test_command_runs_dry_run_and_real_import_and_rejects_unknown_actor(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('diagnostics', $this->diagnosticsRow());

        $this->assertSame(0, Artisan::call('legacy:import', ['--dry-run' => true]));
        $this->assertSame(0, Patient::query()->count());

        $this->assertSame(0, Artisan::call('legacy:import', ['--actor' => $this->actor->id]));
        $this->assertSame(1, Patient::query()->count());

        $this->assertSame(0, Artisan::call('legacy:import', ['--actor' => $this->actor->id]));
        $this->assertSame(1, Patient::query()->count());

        $this->assertSame(1, Artisan::call('legacy:import', ['--actor' => 999999]));
    }

    public function test_legacy_users_are_inventoried_but_never_imported_as_staff(): void
    {
        $this->seedCatalog();
        $this->legacyInsert('users', [
            'name' => 'Juan Dela Cruz',
            'email' => 'juan@example.com',
            'password' => null,
            'role' => 'client',
        ]);
        $this->legacyInsert('diagnostics', $this->diagnosticsRow());

        $summary = $this->service->import($this->actor);

        $this->assertSame(1, $summary['legacy_users_count']);
        $this->assertSame(1, User::query()->count());
        $this->assertSame($this->actor->id, User::query()->sole()->id);
        $this->assertSame(1, Patient::query()->count());
    }
}
