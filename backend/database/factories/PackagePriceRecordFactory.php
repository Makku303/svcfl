<?php

namespace Database\Factories;

use App\Modules\Catalog\Models\Package;
use App\Modules\Catalog\Models\PackagePriceRecord;
use App\Modules\IdentityAccess\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PackagePriceRecord>
 */
class PackagePriceRecordFactory extends Factory
{
    protected $model = PackagePriceRecord::class;

    public function definition(): array
    {
        return [
            'package_id' => Package::factory(),
            'unit_price' => fake()->randomFloat(2, 100, 2000),
            'effective_from' => now()->startOfDay(),
            'effective_to' => null,
            'recorded_by' => User::factory(),
        ];
    }
}
