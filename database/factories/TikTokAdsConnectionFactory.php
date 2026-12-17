<?php

namespace Database\Factories;

use App\Models\TikTokAdsConnection;
use App\Models\User;
use App\Models\Website;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TikTokAdsConnection>
 */
class TikTokAdsConnectionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'website_id' => Website::factory(),
            'connected_by' => User::factory(),
            'advertiser_id' => (string) fake()->unique()->numberBetween(1, 9999999),
            'binding' => hash('sha256', fake()->uuid()),
            'access_token' => fake()->sha256(),
        ];
    }
}
