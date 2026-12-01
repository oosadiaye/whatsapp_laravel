<?php

namespace Database\Factories;

use App\Models\Platform;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Platform> */
class PlatformFactory extends Factory
{
    protected $model = Platform::class;

    public function definition(): array
    {
        $name = fake()->unique()->company();

        return [
            'user_id' => User::factory(),
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(4)),
            'base_url' => 'https://platform-'.Str::lower(Str::random(6)).'.example.com',
            'token' => 'tok_'.Str::random(32),
            'is_active' => true,
            'sync_interval_minutes' => 15,
            'sync_contacts' => false,
        ];
    }
}
