<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use JeffersonGoncalves\HelpDesk\Http\Controllers\MailgunWebhookController;
use JeffersonGoncalves\HelpDesk\Http\Controllers\PostmarkWebhookController;
use JeffersonGoncalves\HelpDesk\Http\Controllers\SendGridWebhookController;
use JeffersonGoncalves\HelpDesk\Mail\Drivers\MailgunDriver;
use JeffersonGoncalves\HelpDesk\Mail\Drivers\PostmarkDriver;
use JeffersonGoncalves\HelpDesk\Mail\Drivers\ResendDriver;
use JeffersonGoncalves\HelpDesk\Mail\Drivers\SendGridDriver;
use JeffersonGoncalves\HelpDesk\Mail\SenderCheck;
use JeffersonGoncalves\HelpDesk\Mail\SenderCheckResult;
use JeffersonGoncalves\HelpDesk\Models\InboundEmail;

it('keeps the mark of an automatic email that comes in through a webhook', function (string $controller, array $payload) {
    app($controller)(Request::create('/', 'POST', $payload));

    expect(InboundEmail::sole())
        ->status->toBe('pending')
        ->headers->toBe(['auto-submitted' => 'auto-replied']);
})->with([
    'mailgun, form post' => [MailgunWebhookController::class, [
        'sender' => 'jane@example.com',
        'message-headers' => json_encode([['Subject', 'Away'], ['Auto-Submitted', 'auto-replied']]),
    ]],
    'mailgun, json post' => [MailgunWebhookController::class, [
        'sender' => 'jane@example.com',
        'message-headers' => [['Auto-Submitted', 'auto-replied']],
    ]],
    'sendgrid' => [SendGridWebhookController::class, [
        'from' => 'jane@example.com',
        'headers' => "Message-ID: <a@sg>\nAuto-Submitted: auto-replied\nSubject: Away",
    ]],
    'postmark' => [PostmarkWebhookController::class, [
        'From' => 'jane@example.com',
        'Headers' => [['Name' => 'Auto-Submitted', 'Value' => 'auto-replied']],
    ]],
]);

it('parses a mailgun webhook payload', function () {
    $parsed = (new MailgunDriver)->parseWebhookPayload([
        'Message-Id' => '<abc@mg>',
        'In-Reply-To' => '<reply@mg>',
        'sender' => 'sender@example.com',
        'recipient' => 'support@example.com',
        'subject' => 'Help needed',
        'body-plain' => 'Plain body',
        'body-html' => '<p>HTML body</p>',
    ]);

    expect($parsed)
        ->message_id->toBe('<abc@mg>')
        ->in_reply_to->toBe('<reply@mg>')
        ->from->toBe('sender@example.com')
        ->subject->toBe('Help needed')
        ->text_body->toBe('Plain body')
        ->html_body->toBe('<p>HTML body</p>')
        ->and($parsed['to_addresses'])->toBe(['support@example.com']);

    expect((new MailgunDriver)->getDriverName())->toBe('mailgun');
});

it('parses a sendgrid webhook payload', function () {
    $parsed = (new SendGridDriver)->parseWebhookPayload([
        'headers' => "Message-ID: <abc@sg>\nIn-Reply-To: <reply@sg>\nReferences: <ref@sg>",
        'envelope' => json_encode(['to' => ['support@example.com']]),
        'from' => 'Sender <sender@example.com>',
        'subject' => 'Subject line',
        'text' => 'Body text',
        'html' => '<p>Body</p>',
    ]);

    expect($parsed)
        ->message_id->toBe('<abc@sg>')
        ->in_reply_to->toBe('<reply@sg>')
        ->references->toBe('<ref@sg>')
        ->subject->toBe('Subject line')
        ->text_body->toBe('Body text')
        ->and($parsed['to_addresses'])->toBe(['support@example.com']);

    expect((new SendGridDriver)->getDriverName())->toBe('sendgrid');
});

it('parses a postmark webhook payload', function () {
    $parsed = (new PostmarkDriver)->parseWebhookPayload([
        'MessageID' => 'pm-123',
        'FromFull' => ['Email' => 'sender@example.com', 'Name' => 'Sender Name'],
        'ToFull' => [['Email' => 'support@example.com']],
        'CcFull' => [['Email' => 'cc@example.com']],
        'Subject' => 'A subject',
        'TextBody' => 'Text body',
        'HtmlBody' => '<p>HTML</p>',
        'StrippedTextReply' => 'Just the reply',
        'Headers' => [
            ['Name' => 'In-Reply-To', 'Value' => '<reply@pm>'],
            ['Name' => 'References', 'Value' => '<ref@pm>'],
        ],
        'Attachments' => [
            ['Name' => 'file.pdf', 'Content' => 'base64data', 'ContentType' => 'application/pdf', 'ContentLength' => 10],
        ],
    ]);

    expect($parsed)
        ->message_id->toBe('pm-123')
        ->from->toBe('sender@example.com')
        ->from_name->toBe('Sender Name')
        ->in_reply_to->toBe('<reply@pm>')
        ->references->toBe('<ref@pm>')
        ->stripped_reply->toBe('Just the reply')
        ->and($parsed['to_addresses'])->toBe(['support@example.com'])
        ->and($parsed['cc_addresses'])->toBe(['cc@example.com'])
        ->and($parsed['attachments'])->toHaveCount(1)
        ->and($parsed['attachments'][0]['filename'])->toBe('file.pdf');

    expect((new PostmarkDriver)->getDriverName())->toBe('postmark');
});

it('parses a resend webhook payload from the data wrapper', function () {
    $parsed = (new ResendDriver)->parseWebhookPayload([
        'type' => 'email.received',
        'data' => [
            'message_id' => '<abc@resend>',
            'email_id' => 'email_123',
            'from' => 'sender@example.com',
            'to' => ['support@example.com'],
            'subject' => 'Resend subject',
        ],
    ]);

    expect($parsed)
        ->message_id->toBe('<abc@resend>')
        ->email_id->toBe('email_123')
        ->from->toBe('sender@example.com')
        ->subject->toBe('Resend subject')
        ->text_body->toBeNull()
        ->and($parsed['to_addresses'])->toBe(['support@example.com']);
});

it('fetches resend email content from the receiving api and decodes its headers', function () {
    Http::fake([
        'api.resend.com/emails/receiving/email_123' => Http::response([
            'text' => 'Fetched text body',
            'html' => '<p>Fetched HTML</p>',
            'headers' => [
                'in-reply-to' => '<reply@resend>',
                'from' => '"Jane Doe" <jane@example.com>',
                'date' => '"2026-12-25T13:10:28.000Z"',
                'received' => '["from a by b","from c by d"]',
            ],
            'authentication' => ['spf' => 'pass', 'dkim' => 'pass', 'dmarc' => 'pass'],
        ], 200),
    ]);

    $content = (new ResendDriver)->fetchEmailContent('email_123', 're_test_key');

    expect($content)
        ->text_body->toBe('Fetched text body')
        ->html_body->toBe('<p>Fetched HTML</p>')
        ->in_reply_to->toBe('<reply@resend>')
        ->from->toBe('"Jane Doe" <jane@example.com>')
        ->authentication->toBe(['spf' => 'pass', 'dkim' => 'pass', 'dmarc' => 'pass'])
        ->and($content['headers']['date'])->toBe('2026-12-25T13:10:28.000Z')
        ->and($content['headers']['received'])->toBe(['from a by b', 'from c by d']);
});

it('keeps a repeated resend header in its order, so a result of the sender does not replace ours', function (array $headers) {
    Http::fake(['api.resend.com/*' => Http::response(['headers' => $headers])]);

    $content = (new ResendDriver)->fetchEmailContent('email_123', 're_test_key');

    expect($content['headers']['authentication-results'])->toBe(['mx.example.net; dmarc=fail', 'mx.example.net; dmarc=pass header.from=example.com'])
        ->and(SenderCheck::evaluate($content['headers'], 'jane@example.com', ['mx.example.net']))->toBe(SenderCheckResult::Failed);
})->with([
    'list' => [[
        ['name' => 'Authentication-Results', 'value' => 'mx.example.net; dmarc=fail'],
        ['name' => 'Subject', 'value' => 'Hello'],
        ['name' => 'authentication-results', 'value' => 'mx.example.net; dmarc=pass header.from=example.com'],
    ]],
    'map' => [[
        'Authentication-Results' => 'mx.example.net; dmarc=fail',
        'authentication-results' => 'mx.example.net; dmarc=pass header.from=example.com',
    ]],
]);

it('verifies a valid resend svix signature', function () {
    $rawSecret = 'raw-secret-bytes';
    $secret = 'whsec_'.base64_encode($rawSecret);
    $svixId = 'msg_1';
    $svixTimestamp = (string) time();
    $payload = '{"type":"email.received"}';

    $secretBytes = $rawSecret;
    $signedContent = "{$svixId}.{$svixTimestamp}.{$payload}";
    $signature = base64_encode(hash_hmac('sha256', $signedContent, $secretBytes, true));

    $valid = (new ResendDriver)->verifyWebhookSignature($payload, [
        'svix-id' => $svixId,
        'svix-timestamp' => $svixTimestamp,
        'svix-signature' => "v1,{$signature}",
    ], $secret);

    expect($valid)->toBeTrue();
});
