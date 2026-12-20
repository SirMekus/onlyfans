<?php

use App\Models\Account;
use App\Models\Profile;
use Database\Seeders\AccountSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

it('seeds one account per configured key, encrypted, and updates the key when run again', function () {
    config(['services.fans.seed_accounts' => ['default' => 'key-one', 'second' => null]]);
    $this->seed(AccountSeeder::class);

    config(['services.fans.seed_accounts' => ['default' => 'key-rotated', 'second' => 'key-two']]);
    $this->seed(AccountSeeder::class);

    expect(Account::query()->get()->pluck('api_key', 'name')->all())->toBe(['default' => 'key-rotated', 'second' => 'key-two']);
    expect(DB::table('accounts')->pluck('credentials')->implode(' '))
        ->not->toContain('key-rotated')
        ->not->toContain('key-two');
});

it('fails permanently without calling the API when the account has no key', function () {
    config(['services.fans.seed_accounts' => ['default' => 'must-not-be-used']]);
    Http::fake();
    $account = Account::factory()->create(['credentials' => null]);
    $profile = Profile::factory()->withValidData()->for($account)->create();

    runRefresh($profile, handler: 'v2')->assertNotReleased();

    Http::assertNothingSent();
    expect($profile->last_failure_reason)->toBe('permanent_failure')
        ->and($profile->last_failure_message)->toBe('account has no API key')
        ->and($profile->likes)->toBe(120000);
});

it('refuses to fetch through an account that does not exist', function () {
    Http::fake();

    $this->artisan('profiles:fetch', ['username' => 'madison420ivy', '--account' => 'typo', '--sync' => true])->assertFailed();

    expect(Account::query()->count())->toBe(0)->and(Profile::query()->count())->toBe(0);
    Http::assertNothingSent();
});
