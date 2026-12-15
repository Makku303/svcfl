<?php

namespace Tests\Feature\Modules\Catalog;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\ExaminationPriceRecord;
use App\Modules\Catalog\Models\Package;
use App\Modules\Catalog\Models\PackageItem;
use App\Modules\Catalog\Models\PackagePriceRecord;
use App\Modules\Catalog\Models\PackageVersion;
use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Models\AuditEvent;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Visits\Models\Visit;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * C2-T2 verification: catalog management behavior the catalog
 * screens depend on, beyond the C2-T1 happy paths. Covers list/show
 * payloads for inactive, expired, not-yet-effective, and
 * future-priced entries; browse-only denial on every mutating
 * endpoint; double-reactivation rejection; remaining effective-date
 * branches; price/update/reactivation audits; and standalone
 * examination snapshot stability. Synthetic data only; clinical
 * metadata stays null (A1-D07 gate, C2-T3).
 */
class CatalogManagementVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    protected function makeUser(string $roleName): User
    {
        $role = Role::query()->where('name', $roleName)->firstOrFail();

        return User::factory()->create(['role_id' => $role->id]);
    }

    public function test_examination_list_exposes_orderability_price_and_history_for_inactive_future_and_expired_entries(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $staff = $this->makeUser('registration_staff');

        $active = Examination::factory()->create([
            'code' => 'AAA-ACTIVE',
            'name' => 'Active Exam',
            'unit_price' => '450.00',
            'is_active' => true,
        ]);
        ExaminationPriceRecord::factory()->create([
            'examination_id' => $active->id,
            'unit_price' => '400.00',
            'effective_from' => now()->subDays(30),
            'effective_to' => now()->subDay(),
            'recorded_by' => $admin->id,
        ]);
        ExaminationPriceRecord::factory()->create([
            'examination_id' => $active->id,
            'unit_price' => '450.00',
            'effective_from' => now()->subDay(),
            'effective_to' => null,
            'recorded_by' => $admin->id,
        ]);

        $inactive = Examination::factory()->create([
            'code' => 'BBB-INACTIVE',
            'name' => 'Inactive Exam',
            'unit_price' => '300.00',
            'is_active' => false,
            'specimen_type' => 'blood',
            'preparation_instructions' => 'Synthetic preparation note',
        ]);
        ExaminationPriceRecord::factory()->create([
            'examination_id' => $inactive->id,
            'unit_price' => '300.00',
            'effective_from' => now()->subDay(),
            'effective_to' => null,
            'recorded_by' => $admin->id,
        ]);

        $futurePriced = Examination::factory()->create([
            'code' => 'CCC-FUTURE',
            'name' => 'Future Priced Exam',
            'unit_price' => '600.00',
            'is_active' => true,
        ]);
        ExaminationPriceRecord::factory()->create([
            'examination_id' => $futurePriced->id,
            'unit_price' => '600.00',
            'effective_from' => now()->addDays(3),
            'effective_to' => null,
            'recorded_by' => $admin->id,
        ]);

        $expiredPriced = Examination::factory()->create([
            'code' => 'DDD-EXPIRED',
            'name' => 'Expired Priced Exam',
            'unit_price' => '700.00',
            'is_active' => true,
        ]);
        ExaminationPriceRecord::factory()->create([
            'examination_id' => $expiredPriced->id,
            'unit_price' => '700.00',
            'effective_from' => now()->subDays(30),
            'effective_to' => now()->subDays(10),
            'recorded_by' => $admin->id,
        ]);

        $this->actingAs($staff, 'web')
            ->getJson('/api/v1/catalog/examinations')
            ->assertOk()
            ->assertJsonPath('data.0.code', 'AAA-ACTIVE')
            ->assertJsonPath('data.0.is_orderable_now', true)
            ->assertJsonPath('data.0.price_at_now', '450.00')
            ->assertJsonCount(2, 'data.0.price_records')
            ->assertJsonPath('data.0.price_records.0.unit_price', '400.00')
            ->assertJsonPath('data.0.price_records.1.unit_price', '450.00')
            ->assertJsonPath('data.1.code', 'BBB-INACTIVE')
            ->assertJsonPath('data.1.is_active', false)
            ->assertJsonPath('data.1.is_orderable_now', false)
            ->assertJsonPath('data.1.price_at_now', '300.00')
            ->assertJsonPath('data.1.specimen_type', 'blood')
            ->assertJsonPath('data.1.preparation_instructions', 'Synthetic preparation note')
            ->assertJsonPath('data.1.reference_range', null)
            ->assertJsonPath('data.1.critical_threshold', null)
            ->assertJsonPath('data.2.code', 'CCC-FUTURE')
            ->assertJsonPath('data.2.is_orderable_now', false)
            ->assertJsonPath('data.2.price_at_now', '600.00')
            ->assertJsonPath('data.3.code', 'DDD-EXPIRED')
            ->assertJsonPath('data.3.is_orderable_now', false)
            ->assertJsonPath('data.3.price_at_now', '700.00');

        $this->actingAs($staff, 'web')
            ->getJson('/api/v1/catalog/examinations/'.$inactive->id)
            ->assertOk()
            ->assertJsonPath('examination.code', 'BBB-INACTIVE')
            ->assertJsonPath('examination.is_orderable_now', false)
            ->assertJsonPath('examination.price_at_now', '300.00');
    }

    public function test_package_list_exposes_orderability_for_inactive_expired_and_not_yet_effective_packages(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $staff = $this->makeUser('registration_staff');
        $examination = Examination::factory()->create(['code' => 'LIST-EXAM']);

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages', [
                'code' => 'AAA-PKG-ACTIVE',
                'name' => 'Active Package',
                'unit_price' => '1000.00',
                'components' => [['examination_id' => $examination->id, 'quantity' => 1]],
            ])
            ->assertCreated()
            ->assertJsonPath('package.is_orderable_now', true);

        $inactive = Package::factory()->create([
            'code' => 'BBB-PKG-INACTIVE',
            'name' => 'Inactive Package',
            'unit_price' => '800.00',
            'is_active' => false,
        ]);
        PackagePriceRecord::factory()->create([
            'package_id' => $inactive->id,
            'unit_price' => '800.00',
            'effective_from' => now()->subDay(),
            'effective_to' => null,
            'recorded_by' => $admin->id,
        ]);
        $inactiveVersion = PackageVersion::factory()->create([
            'package_id' => $inactive->id,
            'version_number' => 1,
            'effective_from' => null,
            'effective_to' => null,
            'created_by' => $admin->id,
        ]);
        PackageItem::factory()->create([
            'package_id' => $inactive->id,
            'package_version_id' => $inactiveVersion->id,
            'examination_id' => $examination->id,
        ]);

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages', [
                'code' => 'CCC-PKG-EXPIRED',
                'name' => 'Expired Package',
                'unit_price' => '100.00',
                'effective_from' => now()->subDays(30)->toDateTimeString(),
                'effective_to' => now()->subDay()->toDateTimeString(),
                'components' => [['examination_id' => $examination->id]],
            ])
            ->assertCreated()
            ->assertJsonPath('package.is_orderable_now', false);

        $future = $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages', [
                'code' => 'DDD-PKG-FUTURE',
                'name' => 'Not Yet Effective Package',
                'unit_price' => '200.00',
                'effective_from' => now()->addDays(7)->toDateTimeString(),
                'components' => [['examination_id' => $examination->id]],
            ])
            ->assertCreated()
            ->assertJsonPath('package.is_orderable_now', false);

        $this->actingAs($staff, 'web')
            ->getJson('/api/v1/catalog/packages')
            ->assertOk()
            ->assertJsonPath('data.0.code', 'AAA-PKG-ACTIVE')
            ->assertJsonPath('data.0.is_orderable_now', true)
            ->assertJsonPath('data.0.price_at_now', '1000.00')
            ->assertJsonPath('data.0.versions.0.version_number', 1)
            ->assertJsonPath('data.0.versions.0.components.0.examination_code', 'LIST-EXAM')
            ->assertJsonPath('data.0.versions.0.components.0.quantity', 1)
            ->assertJsonPath('data.1.code', 'BBB-PKG-INACTIVE')
            ->assertJsonPath('data.1.is_active', false)
            ->assertJsonPath('data.1.is_orderable_now', false)
            ->assertJsonPath('data.1.price_at_now', '800.00')
            ->assertJsonPath('data.2.code', 'CCC-PKG-EXPIRED')
            ->assertJsonPath('data.2.is_orderable_now', false)
            ->assertJsonPath('data.2.price_at_now', '100.00')
            ->assertJsonPath('data.3.code', 'DDD-PKG-FUTURE')
            ->assertJsonPath('data.3.is_orderable_now', false)
            ->assertJsonPath('data.3.price_at_now', '200.00');

        $futurePackage = Package::query()->findOrFail($future->json('package.id'));
        $this->assertFalse($futurePackage->isOrderableAt(now()));
        $this->assertTrue($futurePackage->isOrderableAt(now()->addDays(8)));
    }

    public function test_package_with_only_a_future_version_is_not_orderable_now_in_the_list_payload(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create(['code' => 'FUTVER-EXAM']);
        $package = Package::factory()->create([
            'code' => 'PKG-FUTVER',
            'unit_price' => '500.00',
            'is_active' => true,
        ]);
        PackagePriceRecord::factory()->create([
            'package_id' => $package->id,
            'unit_price' => '500.00',
            'effective_from' => now()->subDay(),
            'effective_to' => null,
            'recorded_by' => $admin->id,
        ]);
        $version = PackageVersion::factory()->create([
            'package_id' => $package->id,
            'version_number' => 1,
            'effective_from' => now()->addDays(7),
            'effective_to' => null,
            'created_by' => $admin->id,
        ]);
        PackageItem::factory()->create([
            'package_id' => $package->id,
            'package_version_id' => $version->id,
            'examination_id' => $examination->id,
        ]);

        $this->actingAs($admin, 'web')
            ->getJson('/api/v1/catalog/packages')
            ->assertOk()
            ->assertJsonPath('data.0.code', 'PKG-FUTVER')
            ->assertJsonPath('data.0.is_orderable_now', false)
            ->assertJsonPath('data.0.price_at_now', '500.00');

        $this->assertNull($package->currentVersionAt(now()));
        $this->assertSame($version->id, $package->currentVersionAt(now()->addDays(8))?->id);
        $this->assertFalse($package->isOrderableAt(now()));
        $this->assertTrue($package->isOrderableAt(now()->addDays(8)));
    }

    public function test_browse_only_staff_cannot_administer_examinations_on_any_mutating_endpoint(): void
    {
        $staff = $this->makeUser('registration_staff');
        $examination = Examination::factory()->create([
            'code' => 'BRW-EXAM',
            'name' => 'Browse Guard Exam',
            'unit_price' => '100.00',
            'is_active' => true,
        ]);

        $this->actingAs($staff, 'web')
            ->putJson('/api/v1/catalog/examinations/'.$examination->id, ['name' => 'Changed Name'])
            ->assertForbidden();

        $this->actingAs($staff, 'web')
            ->postJson('/api/v1/catalog/examinations/'.$examination->id.'/prices', ['unit_price' => '1.00'])
            ->assertForbidden();

        $this->actingAs($staff, 'web')
            ->postJson('/api/v1/catalog/examinations/'.$examination->id.'/deactivate')
            ->assertForbidden();

        $this->actingAs($staff, 'web')
            ->postJson('/api/v1/catalog/examinations/'.$examination->id.'/reactivate')
            ->assertForbidden();

        $examination->refresh();
        $this->assertSame('Browse Guard Exam', $examination->name);
        $this->assertTrue($examination->is_active);
        $this->assertSame('100.00', (string) $examination->unit_price);
        $this->assertSame(0, ExaminationPriceRecord::query()->where('examination_id', $examination->id)->count());
        $this->assertSame(0, AuditEvent::query()->where('entity_id', $examination->id)->count());
    }

    public function test_browse_only_staff_cannot_administer_packages_on_any_mutating_endpoint(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $staff = $this->makeUser('registration_staff');
        $examination = Examination::factory()->create(['code' => 'BRW-PKG-EXAM']);
        $package = Package::factory()->create([
            'code' => 'BRW-PKG',
            'name' => 'Browse Guard Package',
            'unit_price' => '100.00',
            'is_active' => true,
        ]);
        $version = PackageVersion::factory()->create([
            'package_id' => $package->id,
            'version_number' => 1,
            'created_by' => $admin->id,
        ]);
        PackageItem::factory()->create([
            'package_id' => $package->id,
            'package_version_id' => $version->id,
            'examination_id' => $examination->id,
        ]);

        $this->actingAs($staff, 'web')
            ->putJson('/api/v1/catalog/packages/'.$package->id, ['name' => 'Changed Name'])
            ->assertForbidden();

        $this->actingAs($staff, 'web')
            ->postJson('/api/v1/catalog/packages/'.$package->id.'/prices', ['unit_price' => '1.00'])
            ->assertForbidden();

        $this->actingAs($staff, 'web')
            ->postJson('/api/v1/catalog/packages/'.$package->id.'/versions', [
                'components' => [['examination_id' => $examination->id]],
            ])
            ->assertForbidden();

        $this->actingAs($staff, 'web')
            ->postJson('/api/v1/catalog/packages/'.$package->id.'/deactivate')
            ->assertForbidden();

        $this->actingAs($staff, 'web')
            ->postJson('/api/v1/catalog/packages/'.$package->id.'/reactivate')
            ->assertForbidden();

        $package->refresh();
        $this->assertSame('Browse Guard Package', $package->name);
        $this->assertTrue($package->is_active);
        $this->assertSame(0, PackagePriceRecord::query()->where('package_id', $package->id)->count());
        $this->assertSame(1, PackageVersion::query()->where('package_id', $package->id)->count());
        $this->assertSame(0, AuditEvent::query()->where('entity_id', $package->id)->count());
    }

    public function test_browse_only_staff_can_view_single_inactive_examination_and_package(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $staff = $this->makeUser('registration_staff');

        $examination = Examination::factory()->create([
            'code' => 'VIEW-EXAM',
            'unit_price' => '300.00',
            'is_active' => false,
        ]);
        ExaminationPriceRecord::factory()->create([
            'examination_id' => $examination->id,
            'unit_price' => '300.00',
            'effective_from' => now()->subDay(),
            'effective_to' => null,
            'recorded_by' => $admin->id,
        ]);

        $package = Package::factory()->create([
            'code' => 'VIEW-PKG',
            'unit_price' => '900.00',
            'is_active' => true,
        ]);
        PackagePriceRecord::factory()->create([
            'package_id' => $package->id,
            'unit_price' => '900.00',
            'effective_from' => now()->subDay(),
            'effective_to' => null,
            'recorded_by' => $admin->id,
        ]);
        $version = PackageVersion::factory()->create([
            'package_id' => $package->id,
            'version_number' => 1,
            'created_by' => $admin->id,
        ]);
        PackageItem::factory()->create([
            'package_id' => $package->id,
            'package_version_id' => $version->id,
            'examination_id' => $examination->id,
        ]);

        $this->actingAs($staff, 'web')
            ->getJson('/api/v1/catalog/examinations/'.$examination->id)
            ->assertOk()
            ->assertJsonPath('examination.code', 'VIEW-EXAM')
            ->assertJsonPath('examination.is_orderable_now', false)
            ->assertJsonPath('examination.price_at_now', '300.00');

        $this->actingAs($staff, 'web')
            ->getJson('/api/v1/catalog/packages/'.$package->id)
            ->assertOk()
            ->assertJsonPath('package.code', 'VIEW-PKG')
            ->assertJsonPath('package.is_orderable_now', true)
            ->assertJsonPath('package.price_at_now', '900.00')
            ->assertJsonPath('package.versions.0.version_number', 1);
    }

    public function test_cashier_cannot_browse_packages_or_view_single_catalog_entries(): void
    {
        $cashier = $this->makeUser('cashier');
        $examination = Examination::factory()->create(['code' => 'CASH-EXAM']);
        $package = Package::factory()->create(['code' => 'CASH-PKG']);

        $this->actingAs($cashier, 'web')
            ->getJson('/api/v1/catalog/packages')
            ->assertForbidden();

        $this->actingAs($cashier, 'web')
            ->getJson('/api/v1/catalog/examinations/'.$examination->id)
            ->assertForbidden();

        $this->actingAs($cashier, 'web')
            ->getJson('/api/v1/catalog/packages/'.$package->id)
            ->assertForbidden();
    }

    public function test_unauthenticated_catalog_requests_are_denied(): void
    {
        $examination = Examination::factory()->create(['code' => 'ANON-EXAM']);
        $package = Package::factory()->create(['code' => 'ANON-PKG']);

        $this->getJson('/api/v1/catalog/examinations')->assertUnauthorized();
        $this->getJson('/api/v1/catalog/packages')->assertUnauthorized();
        $this->getJson('/api/v1/catalog/examinations/'.$examination->id)->assertUnauthorized();
        $this->postJson('/api/v1/catalog/examinations/'.$examination->id.'/deactivate')->assertUnauthorized();
        $this->putJson('/api/v1/catalog/packages/'.$package->id, ['name' => 'Anonymous'])->assertUnauthorized();
    }

    public function test_double_reactivation_of_an_active_examination_and_package_is_rejected(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create(['code' => 'REA2-EXAM', 'is_active' => true]);
        $package = Package::factory()->create(['code' => 'REA2-PKG', 'is_active' => true]);

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/examinations/'.$examination->id.'/reactivate')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('is_active');

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages/'.$package->id.'/reactivate')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('is_active');

        $this->assertTrue($examination->refresh()->is_active);
        $this->assertTrue($package->refresh()->is_active);
    }

    public function test_package_price_at_resolves_past_current_and_future_records(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $package = Package::factory()->create(['code' => 'PKG-PRICEAT', 'unit_price' => '999.00']);

        PackagePriceRecord::factory()->create([
            'package_id' => $package->id,
            'unit_price' => '100.00',
            'effective_from' => now()->subDays(30),
            'effective_to' => now()->subDays(10),
            'recorded_by' => $admin->id,
        ]);
        PackagePriceRecord::factory()->create([
            'package_id' => $package->id,
            'unit_price' => '120.00',
            'effective_from' => now()->subDays(10),
            'effective_to' => null,
            'recorded_by' => $admin->id,
        ]);

        $this->assertSame('100.00', $package->priceAt(now()->subDays(20)));
        $this->assertSame('120.00', $package->priceAt(now()));
        $this->assertSame('120.00', $package->priceAt(now()->addDays(5)));
    }

    public function test_current_version_at_returns_null_in_a_gap_between_versions(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create(['code' => 'GAP-EXAM']);
        $package = Package::factory()->create(['code' => 'PKG-GAP', 'is_active' => true]);

        $v1 = PackageVersion::factory()->create([
            'package_id' => $package->id,
            'version_number' => 1,
            'effective_from' => now()->subDays(30),
            'effective_to' => now()->subDays(10),
            'created_by' => $admin->id,
        ]);
        $v2 = PackageVersion::factory()->create([
            'package_id' => $package->id,
            'version_number' => 2,
            'effective_from' => now()->addDays(10),
            'effective_to' => null,
            'created_by' => $admin->id,
        ]);
        PackageItem::factory()->create([
            'package_id' => $package->id,
            'package_version_id' => $v2->id,
            'examination_id' => $examination->id,
        ]);

        $this->assertSame($v1->id, $package->currentVersionAt(now()->subDays(20))?->id);
        $this->assertNull($package->currentVersionAt(now()));
        $this->assertSame($v2->id, $package->currentVersionAt(now()->addDays(11))?->id);
        $this->assertFalse($package->isOrderableAt(now()));
        $this->assertTrue($package->isOrderableAt(now()->addDays(11)));
    }

    public function test_package_version_ending_after_the_package_window_is_rejected(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create(['code' => 'WINEND-EXAM']);

        $created = $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages', [
                'code' => 'PKG-WINEND',
                'name' => 'Windowed Package',
                'unit_price' => '100.00',
                'effective_from' => now()->startOfMonth()->toDateTimeString(),
                'effective_to' => now()->endOfMonth()->toDateTimeString(),
                'components' => [['examination_id' => $examination->id]],
            ])
            ->assertCreated();

        $packageId = $created->json('package.id');

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages/'.$packageId.'/versions', [
                'effective_to' => now()->endOfMonth()->addDay()->toDateTimeString(),
                'components' => [['examination_id' => $examination->id]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('effective_to');

        $this->assertSame(1, PackageVersion::query()->where('package_id', $packageId)->count());
    }

    public function test_package_creation_with_version_window_outside_the_package_window_is_rejected(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create(['code' => 'VERWIN-EXAM']);

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages', [
                'code' => 'PKG-VERWIN',
                'name' => 'Bad Version Window Package',
                'unit_price' => '100.00',
                'effective_from' => now()->startOfMonth()->toDateTimeString(),
                'version_effective_from' => now()->startOfMonth()->subDay()->toDateTimeString(),
                'components' => [['examination_id' => $examination->id]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('effective_from');

        $this->assertSame(0, Package::query()->where('code', 'PKG-VERWIN')->count());
    }

    public function test_package_price_record_with_end_before_start_is_rejected(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $package = Package::factory()->create(['code' => 'PKG-PWIN']);

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages/'.$package->id.'/prices', [
                'unit_price' => '100.00',
                'effective_from' => now()->addDay()->toDateTimeString(),
                'effective_to' => now()->toDateTimeString(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('effective_to');

        $this->assertSame(0, PackagePriceRecord::query()->where('package_id', $package->id)->count());
    }

    public function test_examination_price_recording_is_audited(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create(['code' => 'AUD-PRICE-EXAM', 'unit_price' => '100.00']);

        $response = $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/examinations/'.$examination->id.'/prices', [
                'unit_price' => '200.00',
                'effective_from' => now()->addDays(7)->toDateTimeString(),
            ])
            ->assertCreated();

        $event = AuditEvent::query()
            ->where('action', AuditAction::ExaminationPriceRecorded->value)
            ->where('entity_type', ExaminationPriceRecord::class)
            ->where('entity_id', $response->json('price_record.id'))
            ->first();

        $this->assertNotNull($event);
        $this->assertSame($admin->id, $event->actor_id);
        $this->assertSame('AUD-PRICE-EXAM', $event->details['examination_code']);
        $this->assertSame('200.00', $event->details['unit_price']);
        $this->assertNotNull($event->details['effective_from']);
    }

    public function test_package_price_recording_is_audited(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $package = Package::factory()->create(['code' => 'AUD-PRICE-PKG', 'unit_price' => '1000.00']);

        $response = $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages/'.$package->id.'/prices', [
                'unit_price' => '1200.00',
                'effective_from' => now()->addDays(7)->toDateTimeString(),
            ])
            ->assertCreated();

        $event = AuditEvent::query()
            ->where('action', AuditAction::PackagePriceRecorded->value)
            ->where('entity_type', PackagePriceRecord::class)
            ->where('entity_id', $response->json('price_record.id'))
            ->first();

        $this->assertNotNull($event);
        $this->assertSame($admin->id, $event->actor_id);
        $this->assertSame('AUD-PRICE-PKG', $event->details['package_code']);
        $this->assertSame('1200.00', $event->details['unit_price']);
        $this->assertNotNull($event->details['effective_from']);
    }

    public function test_package_update_and_reactivation_are_audited(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create(['code' => 'AUD-UPD-EXAM']);

        $created = $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages', [
                'code' => 'PKG-AUD2',
                'name' => 'Audited Package',
                'unit_price' => '100.00',
                'components' => [['examination_id' => $examination->id]],
            ])
            ->assertCreated();

        $packageId = $created->json('package.id');

        $this->actingAs($admin, 'web')
            ->putJson('/api/v1/catalog/packages/'.$packageId, ['name' => 'Renamed Audited Package'])
            ->assertOk();

        $updateEvent = AuditEvent::query()
            ->where('action', AuditAction::PackageUpdated->value)
            ->where('entity_type', Package::class)
            ->where('entity_id', $packageId)
            ->first();

        $this->assertNotNull($updateEvent);
        $this->assertSame($admin->id, $updateEvent->actor_id);
        $this->assertContains('name', $updateEvent->details['changed_fields']);

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages/'.$packageId.'/deactivate')
            ->assertOk();

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages/'.$packageId.'/reactivate')
            ->assertOk()
            ->assertJsonPath('package.is_active', true)
            ->assertJsonPath('package.is_orderable_now', true);

        $reactivateEvent = AuditEvent::query()
            ->where('action', AuditAction::PackageReactivated->value)
            ->where('entity_type', Package::class)
            ->where('entity_id', $packageId)
            ->first();

        $this->assertNotNull($reactivateEvent);
        $this->assertSame($admin->id, $reactivateEvent->actor_id);
    }

    public function test_standalone_examination_snapshot_is_unchanged_by_price_rename_and_deactivation(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create([
            'code' => 'SNAP-EXAM2',
            'name' => 'Snapshot Exam',
            'unit_price' => '450.00',
            'specimen_type' => 'blood',
        ]);

        $visit = Visit::factory()->create(['registered_by' => $admin->id]);
        $order = Order::factory()->create(['visit_id' => $visit->id, 'ordered_by' => $admin->id]);
        $orderItem = OrderItem::factory()->create([
            'order_id' => $order->id,
            'examination_id' => $examination->id,
            'description_snapshot' => 'Snapshot Exam',
            'unit_price_snapshot' => '450.00',
            'quantity' => 1,
            'line_total_snapshot' => '450.00',
        ]);

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/examinations/'.$examination->id.'/prices', [
                'unit_price' => '999.00',
            ])
            ->assertCreated();

        $this->actingAs($admin, 'web')
            ->putJson('/api/v1/catalog/examinations/'.$examination->id, ['name' => 'Renamed Snapshot Exam'])
            ->assertOk();

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/examinations/'.$examination->id.'/deactivate')
            ->assertOk()
            ->assertJsonPath('examination.is_orderable_now', false);

        $examination->refresh();
        $this->assertSame('Renamed Snapshot Exam', $examination->name);
        $this->assertSame('999.00', (string) $examination->unit_price);
        $this->assertSame('999.00', $examination->priceAt(now()));
        $this->assertFalse($examination->isOrderableAt(now()));

        $orderItem->refresh();
        $this->assertSame('Snapshot Exam', $orderItem->description_snapshot);
        $this->assertSame('450.00', (string) $orderItem->unit_price_snapshot);
        $this->assertSame('450.00', (string) $orderItem->line_total_snapshot);
        $this->assertSame($examination->id, $orderItem->examination_id);
    }
}
