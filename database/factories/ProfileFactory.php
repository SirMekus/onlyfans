<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\Profile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Profile>
 */
class ProfileFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'account_id' => Account::factory(),
            'username' => fake()->unique()->userName().fake()->numberBetween(1, 9999),
        ];
    }

    /**
     * A profile whose last accepted upstream response was likes=120000, revision=10.
     */
    public function withValidData(int $likes = 120000, int $revision = 10): static
    {
        return $this->state(fn (array $attributes) => [
            'name' => 'Madison Ivy',
            'likes' => $likes,
            'revision' => $revision,
            'data' => ['username' => $attributes['username'], 'likes' => $likes],
            'last_attempted_at' => now()->subDay(),
            'last_succeeded_at' => now()->subDay(),
            'next_refresh_at' => now()->subMinute(),
        ]);
    }
}
