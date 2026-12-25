<?php

use JeffersonGoncalves\HelpDesk\Mail\AutomaticReplyDetector;

it('detects automatic replies from standard headers and system senders', function (array $headers, ?string $from) {
    expect(AutomaticReplyDetector::isAutomatic($headers, $from))->toBeTrue();
})->with([
    'auto-submitted auto-replied' => [['auto-submitted' => 'auto-replied'], null],
    'auto-submitted auto-generated mixed case' => [['AUTO-SUBMITTED' => 'Auto-Generated'], null],
    'auto-submitted as list' => [['Auto-Submitted' => ['no', 'auto-replied']], null],
    'x-autoreply yes' => [['X-Autoreply' => 'yes'], null],
    'x-autorespond yes' => [['x-autorespond' => 'true'], null],
    'precedence bulk' => [['Precedence' => 'bulk'], null],
    'precedence junk' => [['Precedence' => 'junk'], null],
    'precedence list' => [['Precedence' => 'list'], null],
    'precedence auto_reply' => [['Precedence' => 'auto_reply'], null],
    'list-id with precedence' => [['List-Id' => '<news.example.com>', 'Precedence' => 'normal'], null],
    'list-unsubscribe with precedence' => [['List-Unsubscribe' => '<mailto:unsub@example.com>', 'Precedence' => 'normal'], null],
    'empty return-path' => [['Return-Path' => '<>'], null],
    'empty return-path with spaces' => [['Return-Path' => '< >'], null],
    'mailer-daemon from arg' => [[], 'Mail Delivery System <MAILER-DAEMON@mx.example.com>'],
    'postmaster from header' => [['From' => 'postmaster@example.com'], null],
    'name-value list format' => [[['name' => 'Auto-Submitted', 'value' => 'auto-replied']], null],
    'folded auto-submitted header' => [['Auto-Submitted' => "auto-replied;\r\n owner-email=postmaster@example.com"], null],
]);

it('does not flag regular human mail or non-decisive headers', function (array $headers, ?string $from) {
    expect(AutomaticReplyDetector::isAutomatic($headers, $from))->toBeFalse();
})->with([
    'empty headers' => [[], 'alice@example.com'],
    'auto-submitted no' => [['Auto-Submitted' => 'no'], 'alice@example.com'],
    'x-auto-response-suppress alone' => [['X-Auto-Response-Suppress' => 'OOF, AutoReply, All'], 'alice@example.com'],
    'x-autoreply no' => [['X-Autoreply' => 'no'], 'alice@example.com'],
    'list-id without precedence' => [['List-Id' => '<team.example.com>'], 'alice@example.com'],
    'list-unsubscribe without precedence' => [['List-Unsubscribe' => '<mailto:u@example.com>'], 'alice@example.com'],
    'non-empty return-path' => [['Return-Path' => '<alice@example.com>'], 'alice@example.com'],
    'display name postmaster with normal address' => [[], 'Postmaster <alice@example.com>'],
    'normal precedence alone' => [['Precedence' => 'normal'], 'alice@example.com'],
]);
