<?php

namespace Tests\Feature\Modules\Catalog;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\Package;
use App\Modules\Catalog\Models\PackageItem;
use App\Modules\Catalog\Models\PackageVersion;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Visits\Models\Visit;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * C2-T1 acceptance: catalog edits do not mutate historical order
 * snapshots. Orders copy description/price (order_items) and
 * component provenance (ordered_examinations) at order time (C3);
 * this test proves later catalog price, composition, and
 * deactivation changes leave those snapshots untouched while the
 * catalog itself moves on.
 */
class CatalogSnapshotStabilityTest extends TestCase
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

    public function test_catalog_edits_do_not_mutate_historical_order_snapshots(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $cbc = Examination::factory()->create(['code' => 'SNAP-CBC', 'name' => 'Complete Blood Count', 'unit_price' => '450.00']);
        $fbs = Examination::factory()->create(['code' => 'SNAP-FBS', 'name' => 'Fasting Blood Sugar', 'unit_price' => '300.00']);

        $created = $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages', [
                'code' => 'SNAP-PKG',
                'name' => 'Snapshot Package',
                'unit_price' => '2500.00',
                'components' => [
                    ['examination_id' => $cbc->id],
                    ['examination_id' => $fbs->id],
                ],
            ])
            ->assertCreated();

        $package = Package::query()->findOrFail($created->json('package.id'));
        $version = $package->versions()->firstOrFail();

        // A historical order placed against the catalog as it was:
        // package line snapshot + resolved component work items.
        $visit = Visit::factory()->create(['registered_by' => $admin->id]);
        $order = Order::factory()->create(['visit_id' => $visit->id, 'ordered_by' => $admin->id]);
        $orderItem = OrderItem::factory()->forPackage()->create([
            'order_id' => $order->id,
            'package_id' => $package->id,
            'description_snapshot' => 'Snapshot Package',
            'unit_price_snapshot' => '2500.00',
            'quantity' => 1,
            'line_total_snapshot' => '2500.00',
        ]);
        $workItem = OrderedExamination::factory()->create([
            'order_id' => $order->id,
            'order_item_id' => $orderItem->id,
            'examination_id' => $cbc->id,
            'package_id' => $package->id,
            'package_item_id' => PackageItem::query()
                ->where('package_version_id', $version->id)
                ->where('examination_id', $cbc->id)
                ->firstOrFail()
                ->id,
            'description_snapshot' => 'Complete Blood Count',
            'specimen_type_snapshot' => 'blood',
        ]);

        // Later catalog edits: new price, new composition version,
        // examination rename, and package deactivation.
        $this->actingAs($admin, 'web')
            ->putJson('/api/v1/catalog/packages/'.$package->id, ['unit_price' => '3000.00'])
            ->assertOk();

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages/'.$package->id.'/versions', [
                'components' => [['examination_id' => $fbs->id]],
            ])
            ->assertCreated();

        $this->actingAs($admin, 'web')
            ->putJson('/api/v1/catalog/examinations/'.$cbc->id, ['name' => 'Renamed CBC', 'unit_price' => '999.00'])
            ->assertOk();

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages/'.$package->id.'/deactivate')
            ->assertOk();

        // The catalog moved on...
        $this->assertSame('3000.00', (string) $package->refresh()->unit_price);
        $this->assertSame(2, $package->versions()->count());
        $this->assertSame('Renamed CBC', $cbc->refresh()->name);
        $this->assertFalse($package->isOrderableAt(now()));

        // ...but the historical order snapshots are untouched.
        $orderItem->refresh();
        $this->assertSame('Snapshot Package', $orderItem->description_snapshot);
        $this->assertSame('2500.00', (string) $orderItem->unit_price_snapshot);
        $this->assertSame('2500.00', (string) $orderItem->line_total_snapshot);
        $this->assertSame($package->id, $orderItem->package_id);

        $workItem->refresh();
        $this->assertSame('Complete Blood Count', $workItem->description_snapshot);
        $this->assertSame($cbc->id, $workItem->examination_id);
        $this->assertSame($version->id, PackageVersion::query()
            ->whereKey($workItem->packageItem->package_version_id)
            ->value('id'));
        $this->assertSame(1, $workItem->packageItem->package_version_id === $version->id ? 1 : 0);

        // The original version's composition is preserved as-is.
        $this->assertSame(2, $version->refresh()->packageItems()->count());
    }

    public function test_examination_and_package_remain_distinct_catalog_entries(): void
    {
        $admin = $this->makeUser('catalog_administrator');

        $createdExamination = $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/examinations', [
                'code' => 'DIST-EXAM',
                'name' => 'Standalone Exam',
                'unit_price' => '450.00',
            ])
            ->assertCreated();

        $examination = Examination::query()->findOrFail($createdExamination->json('examination.id'));

        $created = $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/packages', [
                'code' => 'DIST-PKG',
                'name' => 'Bundle Package',
                'unit_price' => '900.00',
                'components' => [['examination_id' => $examination->id]],
            ])
            ->assertCreated();

        $packageId = $created->json('package.id');

        // The examination stays independently selectable/priced and
        // the package is a separate entry with its own price.
        $this->actingAs($admin, 'web')
            ->getJson('/api/v1/catalog/examinations/'.$examination->id)
            ->assertOk()
            ->assertJsonPath('examination.code', 'DIST-EXAM')
            ->assertJsonPath('examination.is_orderable_now', true);

        $this->actingAs($admin, 'web')
            ->getJson('/api/v1/catalog/packages/'.$packageId)
            ->assertOk()
            ->assertJsonPath('package.code', 'DIST-PKG')
            ->assertJsonPath('package.unit_price', '900.00')
            ->assertJsonPath('package.is_orderable_now', true);

        $this->assertSame(1, Examination::query()->where('code', 'DIST-EXAM')->count());
        $this->assertSame(1, Package::query()->where('code', 'DIST-PKG')->count());
    }
}
