<?php

namespace Tests\Feature\Modules\Catalog;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\Package;
use App\Modules\Catalog\Models\PackageItem;
use App\Modules\Catalog\Models\PackagePriceRecord;
use App\Modules\Catalog\Models\PackageVersion;
use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Models\AuditEvent;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * C2-T1: package catalog CRUD, composition validation, versioned
 * compositions with effective windows, price records, deactivation,
 * authorization, audit, and historical snapshot stability.
 */
class CatalogPackageApiTest extends TestCase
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

    public function test_catalog_administrator_can_create_a_package_with_components_and_a_first_version(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $cbc = Examination::factory()->create(['code' => 'PKG-CBC', 'name' => 'Complete Blood Count']);
        $fbs = Examination::factory()->create(['code' => 'PKG-FBS', 'name' => 'Fasting Blood Sugar']);

        $response = $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages', [
                'code' => 'PKG-EXEC-001',
                'name' => 'Executive Package',
                'unit_price' => '2500.00',
                'components' => [
                    ['examination_id' => $cbc->id, 'quantity' => 1],
                    ['examination_id' => $fbs->id, 'quantity' => 2],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('package.code', 'PKG-EXEC-001')
            ->assertJsonPath('package.unit_price', '2500.00')
            ->assertJsonPath('package.price_at_now', '2500.00')
            ->assertJsonPath('package.is_orderable_now', true)
            ->assertJsonCount(1, 'package.versions')
            ->assertJsonPath('package.versions.0.version_number', 1)
            ->assertJsonCount(2, 'package.versions.0.components')
            ->assertJsonPath('package.versions.0.components.0.examination_code', 'PKG-CBC')
            ->assertJsonPath('package.versions.0.components.1.quantity', 2);

        $packageId = $response->json('package.id');
        $versionId = $response->json('package.versions.0.id');

        $this->assertDatabaseHas('packages', ['id' => $packageId, 'code' => 'PKG-EXEC-001', 'unit_price' => '2500.00']);
        $this->assertDatabaseHas('package_price_records', [
            'package_id' => $packageId,
            'unit_price' => '2500.00',
            'recorded_by' => $admin->id,
        ]);
        $this->assertDatabaseHas('package_versions', [
            'id' => $versionId,
            'package_id' => $packageId,
            'version_number' => 1,
            'created_by' => $admin->id,
        ]);
        $this->assertDatabaseHas('package_items', [
            'package_id' => $packageId,
            'package_version_id' => $versionId,
            'examination_id' => $cbc->id,
            'quantity' => 1,
        ]);
        $this->assertDatabaseHas('package_items', [
            'package_id' => $packageId,
            'package_version_id' => $versionId,
            'examination_id' => $fbs->id,
            'quantity' => 2,
        ]);
    }

    public function test_package_creation_is_audited(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create();

        $response = $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages', [
                'code' => 'PKG-AUD-001',
                'name' => 'Audited Package',
                'unit_price' => '500.00',
                'components' => [['examination_id' => $examination->id]],
            ])
            ->assertCreated();

        $event = AuditEvent::query()
            ->where('action', AuditAction::PackageCreated->value)
            ->where('entity_type', Package::class)
            ->where('entity_id', $response->json('package.id'))
            ->first();

        $this->assertNotNull($event);
        $this->assertSame($admin->id, $event->actor_id);
        $this->assertSame('PKG-AUD-001', $event->details['code']);
        $this->assertSame([$examination->id], $event->details['component_examination_ids']);
    }

    public function test_package_with_no_components_is_rejected(): void
    {
        $admin = $this->makeUser('catalog_administrator');

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages', [
                'code' => 'PKG-EMPTY',
                'name' => 'Empty Package',
                'unit_price' => '100.00',
                'components' => [],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('components');

        $this->assertSame(0, Package::query()->count());
    }

    public function test_package_with_a_duplicate_component_is_rejected(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create();

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages', [
                'code' => 'PKG-DUP',
                'name' => 'Duplicate Component Package',
                'unit_price' => '100.00',
                'components' => [
                    ['examination_id' => $examination->id],
                    ['examination_id' => $examination->id],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('components.1.examination_id');

        $this->assertSame(0, Package::query()->count());
        $this->assertSame(0, PackageItem::query()->count());
    }

    public function test_package_with_an_unknown_component_is_rejected(): void
    {
        $admin = $this->makeUser('catalog_administrator');

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages', [
                'code' => 'PKG-GHOST',
                'name' => 'Ghost Component Package',
                'unit_price' => '100.00',
                'components' => [['examination_id' => 999999]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('components.0.examination_id');

        $this->assertSame(0, Package::query()->count());
    }

    public function test_package_with_an_inactive_component_is_rejected(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $inactive = Examination::factory()->create(['is_active' => false]);

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages', [
                'code' => 'PKG-INACTIVE',
                'name' => 'Inactive Component Package',
                'unit_price' => '100.00',
                'components' => [['examination_id' => $inactive->id]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('components.0.examination_id');

        $this->assertSame(0, Package::query()->count());
    }

    public function test_package_with_a_non_positive_quantity_is_rejected(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create();

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages', [
                'code' => 'PKG-QTY',
                'name' => 'Bad Quantity Package',
                'unit_price' => '100.00',
                'components' => [['examination_id' => $examination->id, 'quantity' => 0]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('components.0.quantity');

        $this->assertSame(0, Package::query()->count());
    }

    public function test_duplicate_package_code_is_rejected(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create();
        Package::factory()->create(['code' => 'PKG-DUPCODE']);

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages', [
                'code' => 'PKG-DUPCODE',
                'name' => 'Duplicate Code Package',
                'unit_price' => '100.00',
                'components' => [['examination_id' => $examination->id]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');
    }

    public function test_package_saleable_window_with_end_before_start_is_rejected(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create();

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages', [
                'code' => 'PKG-WINDOW',
                'name' => 'Bad Window Package',
                'unit_price' => '100.00',
                'effective_from' => now()->addDay()->toDateTimeString(),
                'effective_to' => now()->toDateTimeString(),
                'components' => [['examination_id' => $examination->id]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('effective_to');

        $this->assertSame(0, Package::query()->count());
    }

    public function test_unauthorized_role_cannot_create_a_package(): void
    {
        $cashier = $this->makeUser('cashier');
        $examination = Examination::factory()->create();

        $this->actingAs($cashier, 'web')
            ->postJson('/api/v1/catalog/packages', [
                'code' => 'PKG-DENY',
                'name' => 'Denied Package',
                'unit_price' => '100.00',
                'components' => [['examination_id' => $examination->id]],
            ])
            ->assertForbidden();

        $this->assertSame(0, Package::query()->count());
    }

    public function test_ordering_staff_can_browse_but_not_administer_packages(): void
    {
        $staff = $this->makeUser('registration_staff');
        $examination = Examination::factory()->create();
        $package = Package::factory()->create(['code' => 'PKG-BROWSE']);
        PackageItem::factory()->create(['package_id' => $package->id, 'examination_id' => $examination->id]);

        $this->actingAs($staff, 'web')
            ->getJson('/api/v1/catalog/packages')
            ->assertOk()
            ->assertJsonPath('data.0.code', 'PKG-BROWSE');

        $this->actingAs($staff, 'web')
            ->postJson('/api/v1/catalog/packages', [
                'code' => 'PKG-BROWSE-2',
                'name' => 'Cannot Create',
                'unit_price' => '100.00',
                'components' => [['examination_id' => $examination->id]],
            ])
            ->assertForbidden();
    }

    public function test_new_version_increments_the_version_number_and_preserves_the_prior_version(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $first = Examination::factory()->create(['code' => 'VER-A']);
        $second = Examination::factory()->create(['code' => 'VER-B']);

        $created = $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages', [
                'code' => 'PKG-VER',
                'name' => 'Versioned Package',
                'unit_price' => '1000.00',
                'components' => [['examination_id' => $first->id]],
            ])
            ->assertCreated();

        $packageId = $created->json('package.id');
        $firstVersionId = $created->json('package.versions.0.id');

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages/'.$packageId.'/versions', [
                'components' => [
                    ['examination_id' => $first->id],
                    ['examination_id' => $second->id],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('version.version_number', 2)
            ->assertJsonCount(2, 'version.components');

        // The prior version and its components are untouched.
        $this->assertDatabaseHas('package_versions', ['id' => $firstVersionId, 'version_number' => 1]);
        $this->assertSame(1, PackageItem::query()->where('package_version_id', $firstVersionId)->count());
        $this->assertSame(2, Package::query()->findOrFail($packageId)->versions()->count());

        $this->assertNotNull(AuditEvent::query()
            ->where('action', AuditAction::PackageVersionCreated->value)
            ->where('entity_type', PackageVersion::class)
            ->first());
    }

    public function test_version_window_outside_the_package_window_is_rejected(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create();

        $created = $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages', [
                'code' => 'PKG-WIN2',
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
                'effective_from' => now()->startOfMonth()->subDay()->toDateTimeString(),
                'components' => [['examination_id' => $examination->id]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('effective_from');

        $this->assertSame(1, PackageVersion::query()->where('package_id', $packageId)->count());
    }

    public function test_overlapping_package_price_window_is_rejected(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $package = Package::factory()->create(['code' => 'PKG-OVL', 'unit_price' => '1000.00']);
        PackagePriceRecord::factory()->create([
            'package_id' => $package->id,
            'unit_price' => '1000.00',
            'effective_from' => now()->subDays(30),
            'effective_to' => null,
            'recorded_by' => $admin->id,
        ]);

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages/'.$package->id.'/prices', [
                'unit_price' => '1100.00',
                'effective_from' => now()->subDays(5)->toDateTimeString(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('effective_from');

        $this->assertSame(1, PackagePriceRecord::query()->where('package_id', $package->id)->count());
    }

    public function test_overlapping_package_version_window_is_rejected(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create();
        $package = Package::factory()->create(['code' => 'PKG-VOVL', 'is_active' => true]);
        PackageVersion::factory()->create([
            'package_id' => $package->id,
            'version_number' => 1,
            'effective_from' => now()->subDays(30),
            'effective_to' => now()->subDays(10),
            'created_by' => $admin->id,
        ]);

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages/'.$package->id.'/versions', [
                'effective_from' => now()->subDays(20)->toDateTimeString(),
                'components' => [['examination_id' => $examination->id]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('effective_from');

        $this->assertSame(1, PackageVersion::query()->where('package_id', $package->id)->count());
    }

    public function test_current_version_at_resolves_by_effective_window(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $package = Package::factory()->create(['code' => 'PKG-CURR', 'is_active' => true]);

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
            'effective_from' => now()->subDays(10),
            'effective_to' => null,
            'created_by' => $admin->id,
        ]);

        $this->assertSame($v1->id, $package->currentVersionAt(now()->subDays(20))?->id);
        $this->assertSame($v2->id, $package->currentVersionAt(now())?->id);
        $this->assertNull($package->currentVersionAt(now()->subDays(40)));
    }

    public function test_recording_a_future_package_price_does_not_change_the_current_price(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $package = Package::factory()->create(['code' => 'PKG-FUT', 'unit_price' => '1000.00']);
        PackagePriceRecord::factory()->create([
            'package_id' => $package->id,
            'unit_price' => '1000.00',
            'effective_from' => now()->subDay(),
            // Bounded so the future record does not overlap (2026-12-15
            // overlap standard); the assertion under test is unchanged.
            'effective_to' => now()->addDays(7),
            'recorded_by' => $admin->id,
        ]);

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages/'.$package->id.'/prices', [
                'unit_price' => '1200.00',
                'effective_from' => now()->addDays(7)->toDateTimeString(),
            ])
            ->assertCreated()
            ->assertJsonPath('price_record.unit_price', '1200.00');

        $this->assertSame('1000.00', (string) $package->refresh()->unit_price);
        $this->assertSame('1000.00', $package->priceAt(now()));
        $this->assertSame('1200.00', $package->priceAt(now()->addDays(8)));
    }

    public function test_expired_package_is_not_orderable_but_remains_readable(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create();

        $created = $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages', [
                'code' => 'PKG-EXP',
                'name' => 'Expired Package',
                'unit_price' => '100.00',
                'effective_from' => now()->subDays(30)->toDateTimeString(),
                'effective_to' => now()->subDay()->toDateTimeString(),
                'components' => [['examination_id' => $examination->id]],
            ])
            ->assertCreated()
            ->assertJsonPath('package.is_orderable_now', false);

        $package = Package::query()->findOrFail($created->json('package.id'));

        $this->assertFalse($package->isOrderableAt(now()));
        $this->assertTrue($package->isOrderableAt(now()->subDays(15)));

        $this->actingAs($admin, 'web')
            ->getJson('/api/v1/catalog/packages/'.$package->id)
            ->assertOk()
            ->assertJsonPath('package.code', 'PKG-EXP');
    }

    public function test_deactivation_makes_the_package_not_orderable_and_is_audited(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create();

        $created = $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages', [
                'code' => 'PKG-DEA',
                'name' => 'Deactivatable Package',
                'unit_price' => '100.00',
                'components' => [['examination_id' => $examination->id]],
            ])
            ->assertCreated();

        $packageId = $created->json('package.id');

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages/'.$packageId.'/deactivate')
            ->assertOk()
            ->assertJsonPath('package.is_active', false)
            ->assertJsonPath('package.is_orderable_now', false);

        $this->assertNotNull(AuditEvent::query()
            ->where('action', AuditAction::PackageDeactivated->value)
            ->where('entity_id', $packageId)
            ->first());
    }

    public function test_double_deactivation_is_rejected(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $package = Package::factory()->create(['code' => 'PKG-DEA2', 'is_active' => false]);

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages/'.$package->id.'/deactivate')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('is_active');
    }

    public function test_reactivation_restores_orderability(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create();

        $created = $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages', [
                'code' => 'PKG-REA',
                'name' => 'Reactivatable Package',
                'unit_price' => '100.00',
                'components' => [['examination_id' => $examination->id]],
            ])
            ->assertCreated();

        $packageId = $created->json('package.id');

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages/'.$packageId.'/deactivate')
            ->assertOk();

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages/'.$packageId.'/reactivate')
            ->assertOk()
            ->assertJsonPath('package.is_active', true)
            ->assertJsonPath('package.is_orderable_now', true);
    }

    public function test_update_with_unit_price_appends_a_package_price_record(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create();

        $created = $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages', [
                'code' => 'PKG-UPD',
                'name' => 'Updatable Package',
                'unit_price' => '100.00',
                'components' => [['examination_id' => $examination->id]],
            ])
            ->assertCreated();

        $packageId = $created->json('package.id');

        $this->actingAs($admin, 'web')
            ->putJson('/api/v1/catalog/packages/'.$packageId, [
                'name' => 'Renamed Package',
                'unit_price' => '150.00',
            ])
            ->assertOk()
            ->assertJsonPath('package.name', 'Renamed Package')
            ->assertJsonPath('package.unit_price', '150.00')
            ->assertJsonPath('package.price_at_now', '150.00');

        $this->assertDatabaseHas('package_price_records', [
            'package_id' => $packageId,
            'unit_price' => '150.00',
            'recorded_by' => $admin->id,
        ]);
    }

    public function test_legacy_unversioned_package_remains_orderable_via_its_items(): void
    {
        $package = Package::factory()->create(['code' => 'PKG-LEGACY', 'is_active' => true, 'unit_price' => '0.00']);
        $examination = Examination::factory()->create();
        PackageItem::factory()->create([
            'package_id' => $package->id,
            'package_version_id' => null,
            'examination_id' => $examination->id,
        ]);

        $this->assertTrue($package->isOrderableAt(now()));
        $this->assertSame('0.00', $package->priceAt(now()));
        $this->assertNull($package->currentVersionAt(now()));
    }

    public function test_package_without_components_is_not_orderable(): void
    {
        $package = Package::factory()->create(['code' => 'PKG-NOCOMP', 'is_active' => true]);

        $this->assertFalse($package->isOrderableAt(now()));
    }
}
