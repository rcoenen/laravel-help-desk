<?php

use JeffersonGoncalves\HelpDesk\Mail\SenderCheck;
use JeffersonGoncalves\HelpDesk\Mail\SenderCheckResult;

it('returns unknown when no trusted authserv ids are configured or none match', function () {
    $headers = [
        'Authentication-Results' => 'mx.example.net; dmarc=pass header.from=example.com',
    ];

    expect(SenderCheck::evaluate($headers, 'alice@example.com', []))->toBe(SenderCheckResult::Unknown)
        ->and(SenderCheck::evaluate($headers, 'alice@example.com', ['other.example.net']))->toBe(SenderCheckResult::Unknown);
});

it('passes on aligned dmarc or dkim equal or parent domain on a dot boundary', function (array $headers, string $from) {
    expect(SenderCheck::evaluate($headers, $from, ['mx.example.net']))->toBe(SenderCheckResult::Passed);
})->with([
    'aligned dmarc pass' => [
        ['Authentication-Results' => 'MX.EXAMPLE.NET; dmarc=pass (p=REJECT) header.from=EXAMPLE.COM'],
        'Alice <alice@example.com>',
    ],
    'dkim pass with exact header.d' => [
        ['Authentication-Results' => 'mx.example.net; dkim=pass header.d=example.com'],
        'alice@example.com',
    ],
    'dkim pass with parent header.d' => [
        ['Authentication-Results' => 'mx.example.net; dkim=pass header.d=example.com'],
        'alice@mail.example.com',
    ],
    'dkim pass with parent header.i' => [
        ['Authentication-Results' => 'mx.example.net; dkim=pass header.i=bounce@example.com'],
        'alice@sub.example.com',
    ],
    'arc auth results folded header' => [
        ['ARC-Authentication-Results' => "i=1; mx.example.net;\r\n\tdkim=pass\r\n\theader.d=example.com"],
        'alice@example.com',
    ],
    'dmarc fail overridden by aligned dkim pass' => [
        ['Authentication-Results' => 'mx.example.net; dmarc=fail header.from=example.com; dkim=pass header.d=example.com'],
        'alice@example.com',
    ],
    'header list of name/value pairs' => [
        [['name' => 'Authentication-Results', 'value' => 'mx.example.net; dmarc=pass header.from="example.com"']],
        'alice@example.com',
    ],
]);

it('fails when dmarc fails without an aligned dkim pass', function () {
    $headers = [
        'Authentication-Results' => 'mx.example.net; dmarc=fail (p=none) header.from=example.com; dkim=pass header.d=other.org',
    ];

    expect(SenderCheck::evaluate($headers, 'alice@example.com', ['mx.example.net']))->toBe(SenderCheckResult::Failed);
});

it('never passes on spf alone', function () {
    $headers = [
        'Authentication-Results' => 'mx.example.net; spf=pass smtp.mailfrom=alice@example.com',
    ];

    expect(SenderCheck::evaluate($headers, 'alice@example.com', ['mx.example.net']))->toBe(SenderCheckResult::Unknown);
});

it('rejects look-alike domains and bare TLDs', function (string $authHeader, string $from) {
    $headers = ['Authentication-Results' => $authHeader];

    expect(SenderCheck::evaluate($headers, $from, ['mx.example.net']))->not->toBe(SenderCheckResult::Passed);
})->with([
    'prefix look-alike dmarc' => ['mx.example.net; dmarc=pass header.from=evil-example.com', 'alice@example.com'],
    'prefix look-alike dkim d' => ['mx.example.net; dkim=pass header.d=example.com', 'alice@evil-example.com'],
    'suffix look-alike dkim i' => ['mx.example.net; dkim=pass header.i=@example.com.evil.com', 'alice@example.com'],
    'more specific subdomain' => ['mx.example.net; dkim=pass header.d=mail.example.com', 'alice@example.com'],
    'mismatched header.d and header.i' => ['mx.example.net; dkim=pass header.d=example.com header.i=@evil.com', 'alice@example.com'],
    'bare tld' => ['mx.example.net; dkim=pass header.d=com', 'alice@example.com'],
]);

it('trusts only the top-most header when the same authserv-id appears multiple times', function () {
    $headers = [
        'Authentication-Results' => [
            'mx.example.net; dmarc=fail header.from=example.com',
            'mx.example.net; dmarc=pass header.from=example.com',
        ],
    ];

    expect(SenderCheck::evaluate($headers, 'alice@example.com', ['mx.example.net']))->toBe(SenderCheckResult::Failed);

    $spfOnTop = [
        'Authentication-Results' => [
            'mx.example.net; spf=pass smtp.mailfrom=alice@example.com',
            'mx.example.net; dmarc=pass header.from=example.com',
        ],
    ];

    expect(SenderCheck::evaluate($spfOnTop, 'alice@example.com', ['mx.example.net']))->toBe(SenderCheckResult::Unknown);

    $arcForgedBelowAuthRes = [
        'Authentication-Results' => 'mx.example.net; dmarc=fail header.from=example.com',
        'ARC-Authentication-Results' => 'i=1; mx.example.net; dmarc=pass header.from=example.com',
    ];

    expect(SenderCheck::evaluate($arcForgedBelowAuthRes, 'alice@example.com', ['mx.example.net']))->toBe(SenderCheckResult::Failed);
});

it('ignores spoofed results inside RFC 5322 comments and handles malformed/long input quickly', function () {
    $commentSpoof = [
        'Authentication-Results' => 'mx.example.net (dmarc=pass; header.from=example.com); dmarc=fail (nested (dmarc=pass) reason) header.from=example.com',
    ];

    expect(SenderCheck::evaluate($commentSpoof, 'alice@example.com', ['mx.example.net']))->toBe(SenderCheckResult::Failed);

    $quotedComment = [
        'Authentication-Results' => 'mx.example.net; dmarc=fail reason="foo (bar; dmarc=pass header.from=example.com)" header.from=example.com',
    ];

    expect(SenderCheck::evaluate($quotedComment, 'alice@example.com', ['mx.example.net']))->toBe(SenderCheckResult::Failed);

    $longHeader = [
        'Authentication-Results' => 'mx.example.net; '.str_repeat('(a (b) c) ', 4000).'dmarc=pass header.from=example.com',
    ];

    $start = microtime(true);
    expect(SenderCheck::evaluate($longHeader, 'alice@example.com', ['mx.example.net']))->toBe(SenderCheckResult::Passed);
    expect(microtime(true) - $start)->toBeLessThan(1.0);

    $doubleAt = [
        'Authentication-Results' => 'mx.example.net; dmarc=pass header.from=example.com',
    ];

    expect(SenderCheck::evaluate($doubleAt, 'alice@evil.com@example.com', ['mx.example.net']))->toBe(SenderCheckResult::Unknown);
});
