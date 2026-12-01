<?php

namespace Database\Factories;

use App\Models\Platform;
use App\Models\PlatformTenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PlatformTenant> */
class PlatformTenantFactory extends Factory
{
    protected $model = PlatformTenant::class;

    public function definition(): array
    {
        return [
            'platform_id' => Platform::factory(),
            'external_id' => (string) fake()->unique()->numberBetween(1, 9_999_999),
            'name' => fake()->company(),
            'slug' => null,
            'domain' => null,
            'url' => null,
            'status' => PlatformTenant::STATUS_ACTIVE,
            'plan' => 'Standard',
            'owner_name' => fake()->name(),
            'owner_email' => fake()->unique()->safeEmail(),
            'owner_phone' => '+23480'.fake()->numerify('########'),
            'synced_at' => now(),
        ];
    }
}
