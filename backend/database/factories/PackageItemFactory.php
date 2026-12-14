<?php

namespace Database\Factories;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\Package;
use App\Modules\Catalog\Models\PackageItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PackageItem>
 */
class PackageItemFactory extends Factory
{
    protected $model = PackageItem::class;

    public function definition(): array
    {
        return [
            'package_id' => Package::factory(),
            'examination_id' => Examination::factory(),
            'quantity' => 1,
        ];
    }
}
