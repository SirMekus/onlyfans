<?php

use App\Support\RedactSecrets;

it('masks secret-looking keys at any depth', function () {
    $redacted = (new RedactSecrets)->redact([
        'profile_id' => 7,
        'headers' => ['Cookie' => 'sess=abc', 'Accept' => 'application/json', 'x-bc' => 'abc'],
        'token' => 'abc',
        'credentials' => ['api_key' => 'ofapi_abc'],
        'apiKey' => 'ofapi_abc',
    ]);

    expect($redacted)->toBe([
        'profile_id' => 7,
        'headers' => ['Cookie' => '[redacted]', 'Accept' => 'application/json', 'x-bc' => '[redacted]'],
        'token' => '[redacted]',
        'credentials' => '[redacted]',
        'apiKey' => '[redacted]',
    ]);
});
