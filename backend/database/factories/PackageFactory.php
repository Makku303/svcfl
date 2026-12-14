<?php

namespace Database\Factories;

use App\Modules\Catalog\Models\Package;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Package>
 */
class PackageFactory extends Factory
{
    protected $model = Package::class;

    private static int $sequence = 0;

    public function definition(): array
    {
        self::$sequence++;

        return [
            'code' => sprintf('PKG-%04d', self::$sequence),
            'name' => fake()->words(2, true).' package',
            'description' => fake()->sentence(),
            'unit_price' => fake()->randomFloat(2, 100, 2000),
            'is_active' => true,
            'effective_from' => null,
            'effective_to' => null,
        ];
    }
}
