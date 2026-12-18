<?php

namespace Database\Factories;

use App\Models\Account;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Account>
 */
class AccountFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'acct-'.fake()->unique()->lexify('????????'),
            'credentials' => ['api_key' => fake()->sha1()],
            'max_concurrency' => 2,
        ];
    }
}
