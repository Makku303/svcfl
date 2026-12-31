<?php

namespace Tests\Feature\Modules\Catalog;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\Package;
use App\Modules\Catalog\Models\PackageItem;
use App\Modules\Catalog\Models\PackageVersion;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_package_has_component_examinations(): void
    {
        $package = Package::factory()->create();
        $examination = Examination::factory()->create();
        $item = PackageItem::factory()->create([
            'package_id' => $package->id,
            'examination_id' => $examination->id,
        ]);

        $this->assertTrue($package->fresh()->packageItems->contains($item));
        $this->assertSame($examination->id, $item->examination->id);
        $this->assertSame($package->id, $item->package->id);
    }

    public function test_duplicate_examination_code_is_rejected(): void
    {
        Examination::factory()->create(['code' => 'CBC-001']);

        $this->expectException(QueryException::class);

        Examination::factory()->create(['code' => 'CBC-001']);
    }

    public function test_duplicate_package_code_is_rejected(): void
    {
        Package::factory()->create(['code' => 'PKG-EXEC']);

        $this->expectException(QueryException::class);

        Package::factory()->create(['code' => 'PKG-EXEC']);
    }

    public function test_same_examination_cannot_be_listed_twice_in_one_package_version(): void
    {
        // C2-T1: composition uniqueness is version-scoped
        // (unique(package_version_id, examination_id)) so the same
        // examination can appear in successive versions. The
        // per-package duplicate rule for unversioned legacy rows is
        // enforced by ManageCatalogService::resolveComponents.
        $package = Package::factory()->create();
        $examination = Examination::factory()->create();
        $version = PackageVersion::factory()->create([
            'package_id' => $package->id,
        ]);
        PackageItem::factory()->create([
            'package_id' => $package->id,
            'package_version_id' => $version->id,
            'examination_id' => $examination->id,
        ]);

        $this->expectException(QueryException::class);

        PackageItem::factory()->create([
            'package_id' => $package->id,
            'package_version_id' => $version->id,
            'examination_id' => $examination->id,
        ]);
    }

    public function test_package_with_items_cannot_be_deleted(): void
    {
        $package = Package::factory()->create();
        PackageItem::factory()->create(['package_id' => $package->id]);

        $this->expectException(QueryException::class);

        $package->delete();
    }

    public function test_examination_in_package_cannot_be_deleted(): void
    {
        $examination = Examination::factory()->create();
        PackageItem::factory()->create(['examination_id' => $examination->id]);

        $this->expectException(QueryException::class);

        $examination->delete();
    }

    public function test_examination_clinical_metadata_defaults_to_null(): void
    {
        $examination = Examination::factory()->create();

        $this->assertNull($examination->reference_range);
        $this->assertNull($examination->critical_threshold);
        $this->assertTrue($examination->is_active);
    }
}
