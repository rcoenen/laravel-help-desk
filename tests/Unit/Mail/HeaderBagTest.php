<?php

use JeffersonGoncalves\HelpDesk\Mail\HeaderBag;

it('reads headers from map, list of values, and list of name/value pairs case-insensitively', function () {
    $fromMap = HeaderBag::from([
        'X-Custom' => 'alpha',
        'Authentication-Results' => ['mx1.example.test; dmarc=pass', 'mx2.example.test; dmarc=fail'],
    ]);

    expect($fromMap->has('x-custom'))->toBeTrue()
        ->and($fromMap->first('X-CUSTOM'))->toBe('alpha')
        ->and($fromMap->all('authentication-results'))->toBe([
            'mx1.example.test; dmarc=pass',
            'mx2.example.test; dmarc=fail',
        ])
        ->and($fromMap->first('missing'))->toBeNull()
        ->and($fromMap->has('missing'))->toBeFalse();

    $fromPairs = HeaderBag::from([
        ['name' => 'Return-Path', 'value' => '<>'],
        ['Name' => 'Auto-Submitted', 'Value' => 'auto-replied'],
        (object) ['name' => 'Received', 'value' => 'first'],
        (object) ['Name' => 'received', 'Value' => 'second'],
    ]);

    expect($fromPairs->first('return-path'))->toBe('<>')
        ->and($fromPairs->first('AUTO-SUBMITTED'))->toBe('auto-replied')
        ->and($fromPairs->all('received'))->toBe(['first', 'second']);
});

it('unfolds folded header lines and skips null entries', function () {
    $bag = HeaderBag::from([
        'Authentication-Results' => "mx.example.test;\r\n\tdmarc=pass\n  header.from=example.com",
        'X-Ignored' => null,
    ]);

    expect($bag->first('authentication-results'))->toBe('mx.example.test; dmarc=pass header.from=example.com')
        ->and($bag->has('x-ignored'))->toBeFalse();
});
