<?php

use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use JeffersonGoncalves\HelpDesk\Enums\CommentType;
use JeffersonGoncalves\HelpDesk\Enums\TicketStatus;
use JeffersonGoncalves\HelpDesk\Events\GuestMailFailed;
use JeffersonGoncalves\HelpDesk\Events\InboundEmailProcessed;
use JeffersonGoncalves\HelpDesk\Events\InboundEmailReceived;
use JeffersonGoncalves\HelpDesk\Exceptions\TicketNotFoundException;
use JeffersonGoncalves\HelpDesk\Exceptions\UnauthorizedOperatorException;
use JeffersonGoncalves\HelpDesk\Listeners\ProcessInboundEmail;
use JeffersonGoncalves\HelpDesk\Models\Department;
use JeffersonGoncalves\HelpDesk\Models\EmailChannel;
use JeffersonGoncalves\HelpDesk\Models\InboundEmail;
use JeffersonGoncalves\HelpDesk\Models\OutboundEmail;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Notifications\GuestReplyNotification;
use JeffersonGoncalves\HelpDesk\Notifications\GuestTicketConfirmationNotification;
use JeffersonGoncalves\HelpDesk\Services\CommentService;
use JeffersonGoncalves\HelpDesk\Services\GuestLimit;
use JeffersonGoncalves\HelpDesk\Services\InboundEmailService;
use JeffersonGoncalves\HelpDesk\Services\InboundRecoveryService;
use JeffersonGoncalves\HelpDesk\Services\TicketEraser;
use JeffersonGoncalves\HelpDesk\Services\TicketService;
use JeffersonGoncalves\HelpDesk\Tests\TestUser;

beforeEach(function () {
    Notification::fake();
    Event::listen(InboundEmailReceived::class, ProcessInboundEmail::class);

    $this->department = Department::factory()->create([
        'is_active' => true, 'accepts_guest_mail' => true, 'daily_guest_limit' => 2,
        'reply_text_in_mail' => true, 'mail_confirmation' => true,
        'mail_from_address' => 'support@example.org',
    ]);
    $this->channel = EmailChannel::factory()->driver('resend')->create([
        'department_id' => $this->department->id, 'email_address' => 'support@abc123.resend.app',
    ]);
});

/** @param array<string, mixed> $overrides */
function guestMail(array $overrides = []): InboundEmail
{
    static $n = 0;
    $n++;

    return app(InboundEmailService::class)->store(array_replace([
        'email_channel_id' => test()->channel->id,
        'provider' => 'resend',
        'provider_id' => "guest-{$n}",
        'fetched_at' => now(),
        'message_id' => "<guest-{$n}@example.com>",
        'from_address' => 'jane@example.com',
        'from_name' => 'Jane Doe',
        'to_addresses' => ['support@abc123.resend.app'],
        'subject' => 'A question',
        'text_body' => 'How does it work?',
        'headers' => [],
        'authentication' => ['spf' => 'fail', 'dkim' => 'pass', 'dmarc' => 'pass'],
        'status' => 'pending',
    ], $overrides))->fresh();
}

/** The mail we sent about a ticket, which an answer names. */
function ourMail(Ticket $ticket, string $to = 'jane@example.com'): string
{
    return OutboundEmail::create([
        'ticket_id' => $ticket->id, 'message_id' => $id = '<ours-'.uniqid().'@example.org>', 'to_address' => $to, 'kind' => 'reply',
    ])->message_id;
}

it('opens a ticket for someone without an account, also when an account has that address', function () {
    TestUser::create(['name' => 'Jane', 'email' => 'jane@example.com']);

    $ticket = guestMail()->ticket;

    expect($ticket->isFromGuest())->toBeTrue()
        ->and($ticket->requesterEmail())->toBe('jane@example.com')
        ->and($ticket->department_id)->toBe($this->department->id)
        ->and($ticket->comments()->count())->toBe(0)
        ->and(OutboundEmail::where('kind', OutboundEmail::KIND_CONFIRMATION)->count())->toBe(1);
});

it('adds an answer from the address our mail went to, without the quoted text, and reopens', function () {
    $ticket = guestMail()->ticket;
    app(TicketService::class)->close($ticket);

    $row = guestMail([
        'in_reply_to' => ourMail($ticket),
        'text_body' => "Thanks, one more thing.\n\nOn Fri, 25 Dec 2026 at 13:10, Support <support@example.org> wrote:\n> The older text",
    ]);

    expect($row->ticket_id)->toBe($ticket->id)
        ->and($row->comment->body)->toBe('Thanks, one more thing.')
        ->and($ticket->fresh()->status)->toBe(TicketStatus::Open)
        ->and(Ticket::count())->toBe(1);
});

it('reopens for an answer marked as automatic, which a person may have typed, and confirms nothing', function (string $autoSubmitted) {
    $ticket = guestMail()->ticket;
    app(TicketService::class)->close($ticket);
    $answered = ourMail($ticket);
    $sent = OutboundEmail::count();

    $row = guestMail([
        'in_reply_to' => $answered,
        'headers' => ['auto-submitted' => $autoSubmitted],
    ]);

    expect($row->comment->ticket_id)->toBe($ticket->id)
        ->and($ticket->fresh()->status)->toBe(TicketStatus::Open)
        ->and(OutboundEmail::count())->toBe($sent);
})->with(['auto-replied', 'auto-generated']);

it('gives any other answer a ticket of its own, with a private note', function (array $overrides) {
    $ticket = guestMail()->ticket;

    $row = guestMail(['in_reply_to' => ourMail($ticket)] + $overrides);
    $notes = $row->ticket->comments()->where('is_internal', true)->pluck('body')->implode(' ');

    expect($row->ticket_id)->not->toBe($ticket->id)
        ->and($notes)->toContain($ticket->reference_number)
        ->and(str_contains($notes, e(__('help-desk::emails.inbound.sender_not_verified'))))->toBe(isset($overrides['authentication']))
        ->and($ticket->comments()->count())->toBe(0);
})->with([
    'from another address' => [['from_address' => 'joe@example.com']],
    'from a forged address' => [['authentication' => ['spf' => 'pass', 'dkim' => 'fail', 'dmarc' => 'fail']]],
]);

it('sends no confirmation to an automatic or an unverified sender', function (array $overrides) {
    guestMail($overrides);

    expect(Ticket::count())->toBe(1)
        ->and(OutboundEmail::count())->toBe(0);
})->with([
    'automatic' => [['headers' => ['auto-submitted' => 'auto-replied']]],
    'unverified' => [['authentication' => null]],
]);

it('knows an automatic email by its headers or its sender', function (bool $automatic, array $overrides) {
    expect(guestMail($overrides)->ticket->metadata['mail']['automatic'])->toBe($automatic);
})->with([
    'auto-submitted' => [true, ['headers' => ['auto-submitted' => 'auto-generated; owner-email="a@example.com"']]],
    'auto-submitted twice' => [true, ['headers' => ['auto-submitted' => ['no', 'auto-replied']]]],
    'precedence' => [true, ['headers' => ['Precedence' => 'bulk']]],
    'x-autoreply' => [true, ['headers' => ['x-autoreply' => 'yes']]],
    'x-autorespond' => [true, ['headers' => ['x-autorespond' => 1]]],
    'a bounce' => [true, ['headers' => ['return-path' => '<>']]],
    'a mail server' => [true, ['from_address' => 'MAILER-DAEMON@example.com']],
    'an ordinary email' => [false, ['headers' => [
        'auto-submitted' => 'no', 'precedence' => 'normal', 'x-autoreply' => 'no',
        'return-path' => '<jane@example.com>', 'x-auto-response-suppress' => 'All',
    ]]],
]);

it('gives the confirmation the page an application names for it', function () {
    $notification = new GuestTicketConfirmationNotification(guestMail()->ticket);
    expect($notification->toMail(new AnonymousNotifiable)->markdown)->not->toBeNull();

    config(['help-desk.notifications.guest.confirmation_view' => 'mail.received']);
    $mail = $notification->toMail(new AnonymousNotifiable);

    expect($mail->view)->toBe('mail.received')
        ->and($mail->markdown)->toBeNull()
        ->and($mail->viewData['ticket']->is($notification->ticket))->toBeTrue()
        ->and($mail->subject)->toContain($notification->ticket->reference_number);
});

it('gives the reply the page an application names for it', function () {
    $ticket = guestMail()->ticket;
    $comment = $ticket->comments()->create(['body' => '<p>One &lt;b&gt;</p><p>Two</p><script>x</script>', 'type' => 'reply', 'is_internal' => false]);
    $notification = new GuestReplyNotification($ticket, $comment);
    expect($notification->toMail(new AnonymousNotifiable)->markdown)->not->toBeNull();

    config(['help-desk.notifications.guest.reply_view' => 'mail.reply']);
    $mail = $notification->toMail(new AnonymousNotifiable);

    expect($mail->view)->toBe('mail.reply')
        ->and($mail->markdown)->toBeNull()
        ->and($mail->viewData['ticket']->is($ticket))->toBeTrue()
        ->and($mail->viewData['comment']->is($comment))->toBeTrue()
        ->and($mail->viewData['text'])->toBe("One <b>\n\nTwo")
        ->and($mail->subject)->toContain($ticket->reference_number);
});

it('sends the files of a reply along, and nothing when one is missing', function () {
    Storage::fake('local');
    $staff = TestUser::create(['name' => 'A', 'email' => 'a@example.org']);
    $ticket = guestMail()->ticket;
    $files = [UploadedFile::fake()->createWithContent('Price list.pdf', 'prices'), UploadedFile::fake()->createWithContent('map.txt', 'map')];
    app(CommentService::class)->addNote($ticket, $staff, 'Between us', ['attachments' => [UploadedFile::fake()->create('secret.pdf')]]);
    $comment = app(CommentService::class)->addReply($ticket, $staff, 'See the files', ['attachments' => $files]);
    $notification = new GuestReplyNotification($ticket, $comment);

    $sent = $notification->toMail(new AnonymousNotifiable)->rawAttachments;

    expect($ticket->mailsReplies())->toBeTrue()
        ->and(array_column($sent, 'name'))->toBe(['Price list.pdf', 'map.txt'])
        ->and(array_column($sent, 'data'))->toBe(['prices', 'map']);

    Storage::disk('local')->delete($comment->attachments->last()->file_path);

    expect(fn () => $notification->toMail(new AnonymousNotifiable))->toThrow(RuntimeException::class);

    // The queue tries it again as the same mail, and says so when it gives up.
    $job = unserialize(serialize(new SendQueuedNotifications(new AnonymousNotifiable, $notification, ['mail'])));
    Event::fake([GuestMailFailed::class]);
    $job->failed(new RuntimeException('Disk trouble'));

    expect([$job->tries, $job->backoff()])->toBe([4, [60, 300, 1800]])
        ->and($job->notification->messageId)->toBe($notification->messageId)->toEndWith('>');
    $jane = new AnonymousNotifiable;
    $jane->route('mail', $ticket->requesterEmail());
    expect($notification->shouldSend($jane, 'mail'))->toBeTrue();
    $ticket->delete();
    expect($notification->shouldSend($jane, 'mail'))->toBeFalse();
    Event::assertDispatched(GuestMailFailed::class, fn (GuestMailFailed $event): bool => $event->comment->is($comment) && $event->ticket->is($ticket));
});

it('verifies a sender only when the provider vouches for one address', function (bool $verified, array $overrides) {
    // What the sender writes in the mail itself never counts.
    $mail = $overrides + ['headers' => ['authentication-results' => 'mx.example.net; dkim=pass header.d=example.com; dmarc=pass header.from=example.com']];
    $ticket = guestMail($mail)->ticket;
    $answer = ['in_reply_to' => ourMail($ticket, $overrides['from_address'] ?? 'jane@example.com')] + $mail;

    expect($ticket->metadata['mail']['sender_verified'])->toBe($verified)
        ->and(guestMail($answer)->ticket_id === $ticket->id)->toBe($verified);

    config(['help-desk.email.inbound.verify_sender' => false]);

    expect(guestMail($answer)->ticket_id)->toBe($ticket->id);
})->with(function () {
    foreach (['pass', 'fail', 'gray', 'processing_failed', 'unknown', 'new', null] as $dmarc) {
        foreach (['pass', 'fail', 'gray', 'processing_failed', 'unknown', 'new', null] as $dkim) {
            yield 'dmarc '.($dmarc ?? 'missing').', dkim '.($dkim ?? 'missing') => [
                $dmarc === 'pass' || ($dmarc === 'gray' && $dkim === 'pass'),
                ['authentication' => array_filter(['spf' => 'pass', 'dkim' => $dkim, 'dmarc' => $dmarc])],
            ];
        }
    }

    yield 'no verdict' => [false, ['authentication' => null]];
    yield 'a provider without a say' => [false, ['provider' => 'mailgun']];
    yield 'two addresses in From' => [false, ['from_address' => 'jane@example.com, joe@example.com']];
});

it('locks the department before it counts the tickets of today', function () {
    $connection = $this->department->getConnection();
    $connection->setQueryGrammar(new PostgresGrammar($connection));

    $queries = $connection->pretend(fn () => app(GuestLimit::class)->reached($this->department, 'jane@example.com'));

    expect($queries)->toHaveCount(2)
        ->and($queries[0]['query'])->toContain('help_desk_departments')->toEndWith('for update')
        ->and($queries[1]['query'])->toContain('help_desk_tickets')->toEndWith('for share');
});

it('holds a mail over the daily limit until someone releases it', function () {
    guestMail();
    guestMail();
    $held = guestMail();

    expect(InboundEmail::held()->pluck('id')->all())->toBe([$held->id])
        ->and(Ticket::count())->toBe(2)
        ->and(app(InboundEmailService::class)->release($held))->toBeTrue()
        ->and(app(InboundEmailService::class)->release($held))->toBeFalse();

    expect($held->fresh()->status)->toBe('processed')
        ->and(Ticket::count())->toBe(3);
});

it('checks ownership and deletion on the ticket as it is now', function () {
    $this->department->update(['only_owner_replies' => true]);
    [$first, $second] = [TestUser::create(['name' => 'A', 'email' => 'a@example.org']), TestUser::create(['name' => 'B', 'email' => 'b@example.org'])];
    $ticket = guestMail()->ticket;
    app(TicketService::class)->take($ticket, $first);

    $stale = Ticket::find($ticket->id);
    app(TicketService::class)->takeOver(Ticket::find($ticket->id), $second);

    expect(fn () => app(CommentService::class)->addComment($stale, $first, 'Too late', CommentType::Reply))->toThrow(UnauthorizedOperatorException::class);

    $ticket->delete();

    expect(fn () => app(CommentService::class)->addNote($stale, $first, 'Too late'))->toThrow(TicketNotFoundException::class);
});

it('does not erase a ticket that was restored in the meantime', function () {
    $ticket = guestMail()->ticket;

    expect(app(TicketEraser::class)->erase($ticket, onlyIfDeleted: true))->toBeFalse()
        ->and(Ticket::count())->toBe(1);
});

it('finishes the event and the confirmation that failed after the ticket was saved', function () {
    $broken = true;
    $handled = 0;
    Event::listen(InboundEmailProcessed::class, function () use (&$broken, &$handled) {
        $broken ? throw new RuntimeException('Listener failed.') : $handled++;
    });
    OutboundEmail::updating(function () use (&$broken) {
        $broken && throw new RuntimeException('Stopped before it was handed over.');
    });

    $row = guestMail();

    expect($row->status)->toBe('processed')
        ->and($row->follow_up)->toBe(['processed', 'confirmation']);

    $broken = false;
    $this->travel(1)->hours();
    app(InboundRecoveryService::class)->retryWaiting();
    app(InboundRecoveryService::class)->retryWaiting();

    expect($row->fresh())->follow_up->toBeNull()->error_message->toBeNull()
        ->and($handled)->toBe(1)
        ->and(OutboundEmail::sole()->dispatched_at)->not->toBeNull()
        ->and(Ticket::count())->toBe(1);
});
