<?php

use App\Models\Account;
use App\Models\Profile;
use App\Services\ProfileRegistry;

it('never creates duplicate profiles for the same username', function () {
    $account = Account::factory()->create();
    $registry = app(ProfileRegistry::class);

    $first = $registry->register($account, 'madison420ivy');
    $second = $registry->register($account, '@Madison420Ivy/');

    expect($second->id)->toBe($first->id)->and(Profile::query()->count())->toBe(1);
});

it('returns the existing row when a concurrent insert wins the race', function () {
    $account = Account::factory()->create();
    // The row already exists, so the INSERT inside createOrFirst() hits the unique index.
    $existing = Profile::factory()->for($account)->create(['username' => 'madison420ivy']);

    $profile = app(ProfileRegistry::class)->register($account, 'madison420ivy');

    expect($profile->id)->toBe($existing->id)->and(Profile::query()->count())->toBe(1);
});
