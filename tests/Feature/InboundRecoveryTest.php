<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use JeffersonGoncalves\HelpDesk\Contracts\InboundEmailFilter;
use JeffersonGoncalves\HelpDesk\Events\InboundEmailFailed;
use JeffersonGoncalves\HelpDesk\Events\InboundEmailLocked;
use JeffersonGoncalves\HelpDesk\Events\InboundEmailMatchedHigherChannel;
use JeffersonGoncalves\HelpDesk\Events\InboundEmailReceived;
use JeffersonGoncalves\HelpDesk\Events\InboundEmailRecovered;
use JeffersonGoncalves\HelpDesk\Http\Controllers\ResendWebhookController;
use JeffersonGoncalves\HelpDesk\Listeners\ProcessInboundEmail;
use JeffersonGoncalves\HelpDesk\Models\Department;
use JeffersonGoncalves\HelpDesk\Models\EmailChannel;
use JeffersonGoncalves\HelpDesk\Models\InboundEmail;
use JeffersonGoncalves\HelpDesk\Models\InboundMail;
use JeffersonGoncalves\HelpDesk\Models\PendingFileDeletion;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketAttachment;
use JeffersonGoncalves\HelpDesk\Services\InboundEmailService;
use JeffersonGoncalves\HelpDesk\Services\InboundRecoveryService;
use JeffersonGoncalves\HelpDesk\Services\TicketEraser;
use JeffersonGoncalves\HelpDesk\Services\TicketService;
use JeffersonGoncalves\HelpDesk\Tests\TestUser;

/** A received email as the provider gives it, by id. */
class FakeMailbox
{
    /** @var array<string, array<string, mixed>> */
    public static array $mails = [];

    /** @var array<string, string> */
    public static array $files = [];

    /** @var array<string, array{int, array<string, mixed>}> */
    public static array $errors = [];

    public static function add(string $id, array $overrides = [], array $files = []): void
    {
        $attachments = [];

        foreach ($files as $name => $content) {
            self::$files["{$id}/{$name}"] = $content;
            $attachments[] = ['id' => "{$id}-{$name}", 'filename' => $name, 'content_type' => 'text/plain', 'size' => strlen($content)];
        }

        $at = $overrides['received_for'][0] ?? 'support@abc123.resend.app';

        self::$mails[$id] = array_replace([
            'id' => $id,
            'from' => 'jane@example.com',
            'to' => [$at],
            'cc' => [],
            'received_for' => [$at],
            'created_at' => now()->subHours(2)->toIso8601ZuluString(),
            'subject' => 'Two addresses',
            'message_id' => '<one@example.com>',
            'text' => "Hello\n",
            'html' => null,
            'headers' => ['from' => '"Jane Doe" <jane@example.com>', 'date' => '"2026-12-25T13:10:28.000Z"', 'to' => 'support@example.com'],
            'authentication' => ['spf' => 'pass'],
            'attachments' => $attachments,
        ], $overrides);
    }

    public static function fake(): void
    {
        Http::fake(function ($request) {
            $path = trim((string) parse_url($request->url(), PHP_URL_PATH), '/');
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            if (str_starts_with($path, 'files/')) {
                return Http::response(self::$files[urldecode(substr($path, 6))]);
            }

            // One email per page, so everything after the first is on a later one.
            if ($path === 'emails/receiving') {
                $ids = array_keys(self::$mails);
                $at = isset($query['after']) ? array_search($query['after'], $ids, true) + 1 : 0;
                $item = array_diff_key(self::$mails[$ids[$at]], array_flip(['text', 'html', 'headers', 'received_for']));

                return Http::response(['has_more' => $at < count($ids) - 1, 'data' => [$item]]);
            }

            $id = explode('/', $path)[2];

            if (isset(self::$errors[$id])) {
                return Http::response(self::$errors[$id][1], self::$errors[$id][0]);
            }

            if (str_ends_with($path, '/attachments')) {
                return Http::response(['has_more' => false, 'data' => array_map(fn ($file) => $file + [
                    'download_url' => "https://files.test/files/{$id}/{$file['filename']}",
                ], self::$mails[$id]['attachments'])]);
            }

            return Http::response(self::$mails[$id]);
        });
    }
}

class CodeFilter implements InboundEmailFilter
{
    public function handles(InboundEmail $inboundEmail): bool
    {
        return $inboundEmail->subject === 'code 1234';
    }
}

beforeEach(function () {
    FakeMailbox::$mails = FakeMailbox::$files = FakeMailbox::$errors = [];
    FakeMailbox::fake();
    Storage::fake('local');

    config([
        'help-desk.email.inbound.driver' => 'resend',
        'help-desk.email.inbound.resend.api_key' => 're_test',
    ]);

    Event::listen(InboundEmailReceived::class, ProcessInboundEmail::class);

    $this->user = TestUser::create(['name' => 'Jane', 'email' => 'jane@example.com']);
    $this->low = Department::factory()->create(['is_active' => true]);
    $this->high = Department::factory()->create(['is_active' => true]);

    EmailChannel::factory()->driver('resend')->create([
        'department_id' => $this->low->id, 'email_address' => 'Support@abc123.resend.app',
    ]);
    EmailChannel::factory()->driver('resend')->create([
        'department_id' => $this->high->id, 'email_address' => 'privacy@abc123.resend.app', 'priority' => 10,
    ]);
});

/** @param list<array<string, mixed>>|null $announced */
function arrive(string $id, ?array $announced = null): InboundEmail
{
    $mail = FakeMailbox::$mails[$id];

    return app(InboundEmailService::class)->recordArrival('resend', [
        'email_id' => $id,
        'message_id' => $mail['message_id'],
        'from' => $mail['from'],
        'to_addresses' => $mail['to'],
        'cc_addresses' => $mail['cc'],
        'received_for' => $mail['received_for'],
        'received_at' => $mail['created_at'],
        'subject' => $mail['subject'],
        'attachments_metadata' => $announced ?? $mail['attachments'],
    ])->fresh();
}

it('keeps the verdict of the provider only when it is about the address we store', function (string|array $header, string $theirs, bool $kept) {
    FakeMailbox::add('a', ['from' => $theirs, 'headers' => ['from' => $header], 'authentication' => ['dmarc' => 'pass']]);
    $row = arrive('a');

    expect($row->authentication)->toBe($kept ? ['dmarc' => 'pass'] : null)
        ->and(strtolower((string) $row->from_address))->toBe(is_array($header) ? '' : 'jane@example.com');
})->with([
    'the same' => ['"Doe, Jane" <Jane@Example.com>', 'jane@example.com', true],
    'another address' => ['jane@example.com', 'x@evil.example', false],
    'in a comment' => ['<jane@example.com> (<x@evil.example>)', 'x@evil.example', false],
    'in json' => ['"(<x@evil.example>) jane@example.com"', 'x@evil.example', false],
    'behind null bytes' => ['"(\\\\\\u0000) <x@evil.example> (\\\\\\u0000(\\\\\\u0000()) jane@example.com (\\\\\\u0000))"', 'x@evil.example', false],
    'two headers' => [['jane@example.com', 'x@evil.example'], 'x@evil.example', false],
]);

it('brings in a missed email from a later page, once', function () {
    Event::fake([InboundEmailRecovered::class]);
    FakeMailbox::add('young', ['message_id' => '<young@example.com>', 'created_at' => now()->subMinutes(5)->toIso8601ZuluString()]);
    FakeMailbox::add('known', ['message_id' => '<known@example.com>']);
    FakeMailbox::add('missed', ['message_id' => '<missed@example.com>']);
    arrive('known');

    expect(app(InboundRecoveryService::class)->lastCompletedAt())->toBeNull();

    $this->artisan('help-desk:recover-inbound')->assertSuccessful();
    $this->artisan('help-desk:recover-inbound')->assertSuccessful();

    expect(InboundEmail::pluck('provider_id')->all())->toBe(['known', 'missed'])
        ->and(Ticket::count())->toBe(2)
        ->and(app(InboundRecoveryService::class)->lastCompletedAt())->not->toBeNull();
    Event::assertDispatchedTimes(InboundEmailRecovered::class, 1);
});

it('keeps one row for a webhook that is repeated', function () {
    FakeMailbox::add('a');
    $data = ['email_id' => 'a'] + array_diff_key(FakeMailbox::$mails['a'], array_flip(['text', 'html', 'headers', 'authentication']));

    foreach ([1, 2] as $try) {
        app(ResendWebhookController::class)(Request::create('/', 'POST', ['type' => 'email.received', 'data' => $data]));
    }

    expect(InboundEmail::count())->toBe(1)
        ->and(Ticket::sole()->description)->toBe('Hello');
});

it('makes one ticket in the higher department of an email that arrived twice', function (array $order) {
    // Two real copies of one email, anonymised.
    foreach (['low' => 'copy-support', 'high' => 'copy-privacy'] as $id => $fixture) {
        FakeMailbox::$mails[$id] = ['id' => $id] + json_decode((string) file_get_contents(__DIR__."/../Fixtures/resend/{$fixture}.json"), true);
        FakeMailbox::$files["{$id}/test.txt"] = 'same file';
    }

    foreach ($order as $id) {
        arrive($id);
    }

    expect(Ticket::sole()->department_id)->toBe($this->high->id)
        ->and(InboundEmail::where('status', 'processed')->count())->toBe(2)
        ->and(InboundEmail::first()->from_name)->toBe('Jane Doe')
        ->and(InboundMail::sole()->received_at->utc()->toIso8601ZuluString())->toBe('2026-12-25T13:10:33Z')
        ->and(TicketAttachment::count())->toBe(1)
        ->and(Storage::disk('local')->allFiles())->toBe([TicketAttachment::sole()->file_path]);
})->with([[['low', 'high']], [['high', 'low']]]);

it('matches a public address that is an alias of a channel, with the priority of that channel', function () {
    EmailChannel::where('priority', 10)->first()->update(['settings' => ['aliases' => ['Privacy@example.com']]]);
    FakeMailbox::add('a', ['headers' => ['from' => 'jane@example.com', 'to' => 'support@example.com, "P" <privacy@example.com>']]);

    expect(arrive('a')->ticket->department_id)->toBe($this->high->id);
});

it('takes the sender from exactly one mailbox in the header, and nobody from anything else', function (string $from, ?string $address, ?string $name = null) {
    FakeMailbox::add('a', ['from' => 'alice@example.com', 'headers' => ['from' => $from]]);

    expect(arrive('a')->only(['from_address', 'from_name', 'status']))
        ->toBe(['from_address' => $address, 'from_name' => $name, 'status' => 'failed']);
})->with([
    'an address in the name' => ['"Accounts <alice@example.com>" <bob@example.com>', 'bob@example.com', 'Accounts <alice@example.com>'],
    'escapes and comments' => ['"Doe, \"J\"" (<alice@example.com>) <bob@example.com> (work)', 'bob@example.com', 'Doe, "J"'],
    'the address as its own name' => ["'bob@example.com' <Bob@example.com>", 'Bob@example.com', "'bob@example.com'"],
    'another address as the name' => ['alice@example.com <bob@example.com>', null],
    'two in brackets' => ['Accounts <alice@example.com> <bob@example.com>', null],
    'a list' => ['alice@example.com, bob@example.com', null],
    'a group' => ['Team: bob@example.com;', null],
    'an open quote' => ['"Accounts <alice@example.com> <bob@example.com>', null],
    'one at too many' => ['<alice@example.com@example.org>', null],
    'two headers' => ['["alice@example.com","bob@example.com"]', null],
]);

it('makes two tickets when the text differs or the address is the same', function (array $second) {
    FakeMailbox::add('a');
    FakeMailbox::add('b', $second);
    arrive('a');
    arrive('b');

    expect(Ticket::count())->toBe(2);
})->with([
    'another text' => [['received_for' => ['privacy@abc123.resend.app'], 'text' => 'Something else']],
    'same address' => [[]],
]);

it('tells the app when a second copy of a reply arrives on a higher channel', function () {
    Event::fake([InboundEmailMatchedHigherChannel::class]);
    $ticket = app(TicketService::class)->create([
        'title' => 'Earlier', 'description' => 'x', 'department_id' => $this->low->id, 'email_message_id' => '<earlier@example.com>',
    ], $this->user);
    $headers = ['in-reply-to' => '<earlier@example.com>'];
    FakeMailbox::add('low', ['headers' => $headers]);
    FakeMailbox::add('high', ['headers' => $headers, 'received_for' => ['privacy@abc123.resend.app']]);
    arrive('low');
    arrive('high');

    expect($ticket->comments()->count())->toBe(1)
        ->and(Ticket::sole()->department_id)->toBe($this->low->id);
    Event::assertDispatched(InboundEmailMatchedHigherChannel::class, fn ($event) => $event->ticket->is($ticket)
        && $event->channel->department_id === $this->high->id && $event->comment !== null);
});

it('leaves one ticket after a crash between the ticket and the mark', function () {
    FakeMailbox::add('a');
    $crash = true;
    InboundEmail::updating(function (InboundEmail $row) use (&$crash) {
        if ($crash && $row->status === 'processed') {
            throw new RuntimeException('Crashed.');
        }
    });

    expect(arrive('a')->status)->toBe('failed')
        ->and(Ticket::count())->toBe(0);

    $crash = false;
    $this->travel(1)->hours();
    $this->artisan('help-desk:recover-inbound')->assertSuccessful();

    expect(Ticket::count())->toBe(1)
        ->and(InboundEmail::sole()->status)->toBe('processed');
});

it('keeps a reply with only an attachment and notes a refused file', function () {
    $ticket = app(TicketService::class)->create([
        'title' => 'Earlier', 'description' => 'x', 'department_id' => $this->low->id, 'email_message_id' => '<earlier@example.com>',
    ], $this->user);
    FakeMailbox::add('a', ['text' => null, 'headers' => ['in-reply-to' => '<earlier@example.com>']], ['scan.txt' => 'content', 'run.exe' => 'no']);
    arrive('a');

    $attachment = TicketAttachment::sole();

    expect($attachment->file_name)->toBe('scan.txt')
        ->and($attachment->comment_id)->toBe($ticket->comments()->where('type', 'reply')->sole()->id)
        ->and(Storage::disk('local')->get($attachment->file_path))->toBe('content')
        ->and($ticket->comments()->where('is_internal', true)->sole()->body)->toContain('run.exe');
});

it('does not bring back an erased email, in either copy', function () {
    FakeMailbox::add('low');
    arrive('low');
    $ticket = Ticket::sole();
    app(InboundEmailService::class)->eraseForTicket($ticket);
    $ticket->forceDelete();

    FakeMailbox::add('high', ['received_for' => ['privacy@abc123.resend.app']]);
    $this->artisan('help-desk:recover-inbound')->assertSuccessful();

    $row = InboundEmail::where('provider_id', 'low')->sole();

    expect(Ticket::count())->toBe(0)
        ->and(InboundEmail::pluck('status')->unique()->all())->toBe(['erased'])
        ->and(array_keys(array_filter($row->getAttributes(), fn ($value) => $value !== null)))->toEqualCanonicalizing([
            'id', 'provider', 'provider_id', 'mail_key', 'inbound_mail_id', 'status', 'attempts', 'arrived_at_hash', 'erased_at', 'created_at', 'updated_at',
        ]);
});

it('retries a failed fetch until it gives up', function () {
    Event::fake([InboundEmailFailed::class]);
    config(['help-desk.email.inbound.recovery.max_attempts' => 2]);
    FakeMailbox::add('a');
    FakeMailbox::add('b', ['message_id' => '<two@example.com>']);
    FakeMailbox::$errors = ['a' => [500, []], 'b' => [500, []]];
    arrive('a');

    expect(arrive('b'))->status->toBe('failed')->subject->toBe('Two addresses');

    unset(FakeMailbox::$errors['b']);

    foreach (range(1, 4) as $day) {
        $this->travel(2)->days();
        $this->artisan('help-desk:recover-inbound')->assertSuccessful();
    }

    expect(Ticket::count())->toBe(1)
        ->and(InboundEmail::where('provider_id', 'a')->sole())->attempts->toBe(2)->gave_up_at->not->toBeNull();
    Event::assertDispatchedTimes(InboundEmailFailed::class, 1);
});

it('tries an email it gave up on again when asked, and drops one that was dealt with', function () {
    config(['help-desk.email.inbound.recovery.max_attempts' => 0]);
    FakeMailbox::add('a');
    FakeMailbox::add('b', ['message_id' => '<two@example.com>', 'text' => 'Another text']);
    FakeMailbox::$errors = ['a' => [500, []], 'b' => [500, []]];
    arrive('a');
    arrive('b');
    $this->travel(2)->days();
    $this->artisan('help-desk:recover-inbound')->assertSuccessful();

    // Older by now than what the check itself looks back to.
    $this->travel(28)->days();

    $service = app(InboundEmailService::class);
    [$a, $b] = InboundEmail::orderBy('id')->get()->all();
    expect(InboundEmail::unfinished()->count())->toBe(2)
        ->and($a->gave_up_at)->not->toBeNull()
        ->and($service->dismiss($b))->toBeTrue()
        ->and($service->retry($b))->toBeFalse()
        ->and($service->retry($a))->toBeTrue();

    FakeMailbox::$errors = [];
    config(['help-desk.email.inbound.recovery.max_attempts' => 24]);
    $this->artisan('help-desk:recover-inbound')->assertSuccessful();

    expect(InboundEmail::unfinished()->count())->toBe(0)
        ->and($a->fresh()->status)->toBe('processed')
        ->and($b->fresh()->status)->toBe('ignored')
        ->and(Ticket::count())->toBe(1);
});

it('does not let an email past the daily limit because someone tried it again', function () {
    $failed = InboundEmail::create(['message_id' => '<six@example.com>', 'provider' => 'resend', 'provider_id' => 'six', 'to_addresses' => [], 'status' => 'failed', 'gave_up_at' => now()]);

    expect(app(InboundEmailService::class)->retry($failed))->toBeTrue()
        ->and($failed->released_at)->toBeNull();
});

it('gives up on a locked email once it is too old, and says so', function () {
    Event::fake([InboundEmailFailed::class]);
    FakeMailbox::add('a');
    FakeMailbox::$errors = ['a' => [403, ['statusCode' => 403, 'name' => 'email_above_quota', 'message' => 'x']]];
    arrive('a');

    $this->travel(31)->days();
    $this->artisan('help-desk:recover-inbound');

    expect(InboundEmail::sole())->status->toBe('failed')->gave_up_at->not->toBeNull();
    Event::assertDispatchedTimes(InboundEmailFailed::class, 1);
});

it('drops a waiting email that no check picks up any more, but not one that is planned', function () {
    $waiting = fn (string $id, mixed $next) => InboundEmail::create(['message_id' => $id, 'provider' => 'resend', 'provider_id' => $id, 'to_addresses' => [], 'status' => 'pending', 'next_attempt_at' => $next]);
    [$forgotten, $planned] = [$waiting('a', null), $waiting('b', now()->addDays(32))];
    $service = app(InboundEmailService::class);

    // It may still be under way.
    expect($service->dismiss($forgotten))->toBeFalse();

    $this->travel(31)->days();
    expect($service->dismiss($forgotten))->toBeTrue()
        ->and($service->dismiss($planned))->toBeFalse();
});

it('waits for the content of an email over the quota', function () {
    Event::fake([InboundEmailLocked::class]);
    FakeMailbox::add('a');
    FakeMailbox::$errors = ['a' => [403, ['statusCode' => 403, 'name' => 'email_above_quota', 'message' => 'x']]];

    expect(arrive('a')->status)->toBe('locked');
    $this->artisan('help-desk:recover-inbound');
    Event::assertDispatchedTimes(InboundEmailLocked::class, 1);

    FakeMailbox::$errors = [];
    $this->artisan('help-desk:recover-inbound')->assertSuccessful();

    expect(Ticket::count())->toBe(1);
});

it('uses the fallback department, and lets a filter take an email', function () {
    config([
        'help-desk.email.inbound.fallback_department' => $this->high->slug,
        'help-desk.email.inbound.filters' => [CodeFilter::class],
    ]);
    FakeMailbox::add('a', ['received_for' => ['other@abc123.resend.app']]);
    FakeMailbox::add('b', ['subject' => 'code 1234', 'message_id' => '<two@example.com>']);
    arrive('a');

    expect(arrive('b')->status)->toBe('ignored')
        ->and(Ticket::sole()->department_id)->toBe($this->high->id);
});

it('opens a ticket for an erased email that is sent again to the same address', function () {
    FakeMailbox::add('a');
    arrive('a');
    app(TicketEraser::class)->erase(Ticket::sole());

    FakeMailbox::add('b');

    expect(arrive('b')->status)->toBe('processed')
        ->and(Ticket::count())->toBe(1);
});

it('waits for every attachment that was announced', function (array $listed) {
    FakeMailbox::add('a', files: ['scan.txt' => 'content', 'other.txt' => 'more']);
    $attachments = FakeMailbox::$mails['a']['attachments'];
    FakeMailbox::$mails['a']['attachments'] = $listed;

    expect(arrive('a', $attachments)->status)->toBe('failed');

    FakeMailbox::$mails['a']['attachments'] = $attachments;
    $this->travel(1)->hours();
    $this->artisan('help-desk:recover-inbound')->assertSuccessful();

    expect(InboundEmail::sole()->status)->toBe('processed')
        ->and(TicketAttachment::pluck('file_name')->all())->toBe(['scan.txt', 'other.txt']);
})->with([
    'none listed' => [[]],
    'one listed twice' => [array_fill(0, 2, ['id' => 'a-scan.txt', 'filename' => 'scan.txt', 'content_type' => 'text/plain', 'size' => 7])],
]);

it('takes an earlier row for an arrival only when it is the same email', function () {
    $earlier = fn (string $from, string $text = "Hello\n") => InboundEmail::factory()->processed()->create([
        'message_id' => '<one@example.com>', 'from_address' => $from, 'subject' => 'Two addresses', 'text_body' => $text,
        'to_addresses' => ['support@abc123.resend.app'], 'created_at' => now()->subHours(2)->addMinute(),
    ]);
    $other = $earlier('joe@example.com');
    FakeMailbox::add('a');

    expect(arrive('a')->is($other))->toBeFalse()
        ->and(Ticket::count())->toBe(1)
        ->and($other->fresh()->provider_id)->toBeNull();

    InboundEmail::query()->delete();
    $same = $earlier('jane@example.com');
    FakeMailbox::add('b');

    expect(arrive('b')->is($same))->toBeTrue();

    InboundEmail::query()->delete();
    $changed = $earlier('jane@example.com', 'Something else');
    FakeMailbox::add('c');

    expect(arrive('c')->is($changed))->toBeFalse();
});

it('deletes the files of emails without a ticket at the end of the retention', function () {
    config(['help-desk.email.inbound.filters' => [CodeFilter::class], 'help-desk.email.inbound.recovery.max_attempts' => 1]);
    FakeMailbox::add('ignored', ['subject' => 'code 1234'], ['a.txt' => 'content']);
    FakeMailbox::add('half', ['message_id' => '<two@example.com>'], ['b.txt' => 'content', 'c.txt' => 'content']);
    unset(FakeMailbox::$files['half/c.txt']);

    expect(arrive('ignored')->status)->toBe('ignored')
        ->and(arrive('half')->status)->toBe('failed')
        ->and(Storage::disk('local')->allFiles())->toHaveCount(2);

    // It came in whole but was given up on, for example because it names no single sender.
    InboundEmail::create(['message_id' => '<refused@example.com>', 'provider' => 'resend', 'provider_id' => 'refused', 'to_addresses' => [], 'text_body' => 'Hello', 'status' => 'failed', 'fetched_at' => now(), 'gave_up_at' => now()]);

    foreach ([2, 2, 40] as $days) {
        $this->travel($days)->days();
        app(InboundRecoveryService::class)->retryWaiting();
    }

    // A disk that does not delete must not lose track of the file.
    $disk = Storage::disk('local');
    Storage::set('local', Mockery::mock($disk)->makePartial()->shouldReceive('deleteDirectory')->andReturn(false)->getMock());
    $this->artisan('help-desk:clean-emails')->assertSuccessful();

    expect(InboundEmail::sole()->provider_id)->toBe('half')
        ->and(PendingFileDeletion::count())->toBe(2);

    Storage::set('local', $disk);
    $this->artisan('help-desk:erase-files')->assertSuccessful();

    expect($disk->allFiles())->toBe([]);
});

it('keeps what still waits for someone, however old it is', function () {
    $mail = fn (string $id, array $with): InboundEmail => InboundEmail::create([
        'message_id' => "<{$id}@example.com>", 'provider' => 'resend', 'provider_id' => $id,
        'to_addresses' => [], 'text_body' => 'Hello', 'fetched_at' => now(), ...$with,
    ]);

    $held = $mail('held', ['status' => 'held']);
    $step = $mail('step', ['status' => 'processed', 'follow_up' => ['event' => 'processed']]);
    $done = $mail('done', ['status' => 'processed']);

    // The step was given up on long after the email came in.
    $this->travel(35)->days();
    $step->forceFill(['gave_up_at' => now()])->save();
    $this->artisan('help-desk:clean-emails')->assertSuccessful();

    expect(InboundEmail::unfinished()->pluck('id')->all())->toBe([$held->id, $step->id])
        ->and($held->fresh()->text_body)->toBe('Hello')
        ->and(InboundEmail::find($done->id))->toBeNull();

    app(InboundEmailService::class)->dismiss($held);
    $this->travel(31)->days();
    $this->artisan('help-desk:clean-emails')->assertSuccessful();

    expect(InboundEmail::count())->toBe(0);
});
