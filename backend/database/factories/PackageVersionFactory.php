<?php

namespace Database\Factories;

use App\Modules\Catalog\Models\Package;
use App\Modules\Catalog\Models\PackageVersion;
use App\Modules\IdentityAccess\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PackageVersion>
 */
class PackageVersionFactory extends Factory
{
    protected $model = PackageVersion::class;

    private static int $sequence = 0;

    public function definition(): array
    {
        self::$sequence++;

        return [
            'package_id' => Package::factory(),
            'version_number' => self::$sequence,
            'effective_from' => null,
            'effective_to' => null,
            'created_by' => User::factory(),
        ];
    }
}
