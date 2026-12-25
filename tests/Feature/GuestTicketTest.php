<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use JeffersonGoncalves\HelpDesk\Events\CommentAdded;
use JeffersonGoncalves\HelpDesk\Events\TicketClosed;
use JeffersonGoncalves\HelpDesk\Events\TicketCreated;
use JeffersonGoncalves\HelpDesk\Events\TicketStatusChanged;
use JeffersonGoncalves\HelpDesk\Listeners\LogTicketHistory;
use JeffersonGoncalves\HelpDesk\Listeners\NotifyOperatorsOfTicketActivity;
use JeffersonGoncalves\HelpDesk\Listeners\RecordFirstResponse;
use JeffersonGoncalves\HelpDesk\Listeners\SendCommentAddedNotification;
use JeffersonGoncalves\HelpDesk\Listeners\SendTicketClosedNotification;
use JeffersonGoncalves\HelpDesk\Listeners\SendTicketCreatedNotification;
use JeffersonGoncalves\HelpDesk\Listeners\SendTicketStatusChangedNotification;
use JeffersonGoncalves\HelpDesk\Mail\ThreadResolver;
use JeffersonGoncalves\HelpDesk\Models\Department;
use JeffersonGoncalves\HelpDesk\Models\OutboundEmail;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Notifications\OperatorTicketActivityNotification;
use JeffersonGoncalves\HelpDesk\Services\CommentService;
use JeffersonGoncalves\HelpDesk\Services\ConfirmationMailer;
use JeffersonGoncalves\HelpDesk\Services\DepartmentService;
use JeffersonGoncalves\HelpDesk\Services\GuestLimit;
use JeffersonGoncalves\HelpDesk\Services\TicketService;
use JeffersonGoncalves\HelpDesk\Tests\TestUser;
use Symfony\Component\Mime\Email;

beforeEach(function () {
    config()->set('mail.default', 'array');
    Mail::purge('array');

    Event::subscribe(LogTicketHistory::class);
    Event::listen(TicketCreated::class, SendTicketCreatedNotification::class);
    Event::listen(TicketCreated::class, NotifyOperatorsOfTicketActivity::class);
    Event::listen(TicketStatusChanged::class, SendTicketStatusChangedNotification::class);
    Event::listen(TicketClosed::class, SendTicketClosedNotification::class);
    Event::listen(CommentAdded::class, SendCommentAddedNotification::class);
    Event::listen(CommentAdded::class, NotifyOperatorsOfTicketActivity::class);
    Event::listen(CommentAdded::class, RecordFirstResponse::class);

    $this->department = Department::factory()->create([
        'reply_text_in_mail' => true,
        'mail_from_address' => 'desk@example.org',
        'mail_from_name' => 'The Desk',
    ]);
    $this->operator = TestUser::create(['name' => 'Olga Operator', 'email' => 'olga@example.com']);
});

function guestTicket(array $data = [], string $email = 'Guest@Example.com'): Ticket
{
    return app(TicketService::class)->createForGuest([
        'title' => 'A question',
        'description' => 'My question.',
        'department_id' => test()->department->id,
        'email_message_id' => '<first@guest.example>',
        ...$data,
    ], $email, 'Gerda Guest');
}

/** @return list<Email> */
function mailsSent(): array
{
    return Mail::mailer('array')->getSymfonyTransport()->messages()
        ->map(fn ($sent) => $sent->getOriginalMessage())->values()->all();
}

it('runs a guest ticket through create, reply and close', function () {
    app(DepartmentService::class)->addOperator($this->department, $this->operator);
    Notification::fake();

    // The address belongs to an account: it stays a guest ticket.
    TestUser::create(['name' => 'Account', 'email' => 'guest@example.com']);
    $ticket = guestTicket();

    expect($ticket->fresh()->isFromGuest())->toBeTrue()
        ->and($ticket->requester())->toBeNull()
        ->and($ticket->fresh()->requester_email)->toBe('guest@example.com')
        ->and($ticket->fresh()->requesterName())->toBe('Gerda Guest');

    // Nobody mails an unchecked address on creation; the operator does hear of it.
    Notification::assertSentOnDemandTimes(OperatorTicketActivityNotification::class, 0);
    Notification::assertCount(1);

    $comments = app(CommentService::class);
    $answer = $comments->addGuestReply($ticket, 'guest@example.com', 'Gerda Guest', 'More.');

    // The guest's own reply is news to the operator, no response, and not mailed back.
    expect($answer->fresh()->author_name)->toBe('Gerda Guest')
        ->and($ticket->fresh()->first_response_at)->toBeNull();
    Notification::assertSentToTimes($this->operator, OperatorTicketActivityNotification::class, 2);
    Notification::assertCount(2);

    $comments->addReply($ticket, $this->operator, 'Answer.');
    app(TicketService::class)->close($ticket, $this->operator);

    expect($ticket->fresh()->first_response_at)->not->toBeNull()
        ->and($ticket->fresh()->isClosed())->toBeTrue()
        ->and($ticket->history()->oldest('id')->first()->performer_name)->toBe('Gerda Guest');
    Notification::assertCount(4);
});

it('mails the reply text only when the department says so', function () {
    $ticket = guestTicket();
    $reply = fn () => app(CommentService::class)->addReply(
        $ticket, $this->operator, '<p>It is *fine* &amp; done.</p><p>See <a href="https://example.org/a">this</a><script>x()</script></p>'
    );

    $reply();
    $mail = mailsSent()[0];

    expect($mail->getSubject())->toBe('Re: A question ('.$ticket->reference_number.')')
        ->and($mail->getFrom()[0]->getAddress())->toBe('desk@example.org')
        ->and($mail->getTo()[0]->getAddress())->toBe('guest@example.com')
        ->and($mail->getTextBody())->toContain("It is *fine* & done.\n\nSee this (https://example.org/a)")
        ->and($mail->getHtmlBody())->toContain('It is *fine* &amp; done.')
        ->and($mail->getTextBody().$mail->getHtmlBody())->not->toContain('x()');

    $this->department->update(['reply_text_in_mail' => false]);
    $reply();

    expect(mailsSent())->toHaveCount(2)
        ->and(mailsSent()[1]->getTextBody().mailsSent()[1]->getHtmlBody())->not->toContain('fine');
});

it('never puts reply text in a mail to a requester with an account', function () {
    $user = TestUser::create(['name' => 'Account', 'email' => 'account@example.com']);
    $ticket = Ticket::factory()->forUser($user)->create(['department_id' => $this->department->id]);

    app(CommentService::class)->addReply($ticket, $this->operator, 'Private words.');

    expect(mailsSent())->toHaveCount(1)
        ->and(mailsSent()[0]->getTextBody().mailsSent()[0]->getHtmlBody())->not->toContain('Private words');
});

it('never mails an internal note', function () {
    app(CommentService::class)->addNote(guestTicket(), $this->operator, 'Between us.');

    expect(mailsSent())->toBe([])->and(OutboundEmail::count())->toBe(0);
});

it('records every mail to a guest under the Message-ID it was sent with', function () {
    $ticket = guestTicket();
    app(CommentService::class)->addGuestReply($ticket, 'guest@example.com', null, 'More.', [
        'email_message_id' => '<second@guest.example>',
    ]);
    $comment = app(CommentService::class)->addReply($ticket, $this->operator, 'Answer.');
    app(TicketService::class)->close($ticket);

    [$reply, $closed] = mailsSent();
    $rows = OutboundEmail::query()->orderBy('id')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->message_id)->toBe($reply->getHeaders()->get('Message-ID')->getBodyAsString())
        ->and($rows[0]->message_id)->toEndWith('@example.org>')
        ->and($rows[0]->comment_id)->toBe($comment->id)
        ->and($rows[0]->to_address)->toBe('guest@example.com')
        ->and($rows[1]->message_id)->toBe($closed->getHeaders()->get('Message-ID')->getBodyAsString())
        ->and($reply->getHeaders()->get('In-Reply-To')->getBodyAsString())->toBe('<second@guest.example>')
        ->and($reply->getHeaders()->get('References')->getBodyAsString())->toBe('<first@guest.example> <second@guest.example>');
});

it('sends nothing when the reply itself is rolled back', function () {
    $ticket = guestTicket();

    try {
        DB::transaction(function () use ($ticket) {
            app(CommentService::class)->addReply($ticket, $this->operator, 'Answer.');

            throw new RuntimeException('later failure');
        });
    } catch (RuntimeException) {
    }

    expect(mailsSent())->toBe([])->and(OutboundEmail::count())->toBe(0);
});

it('takes an answer as exact only from the address our mail went to', function () {
    $ticket = guestTicket();
    app(CommentService::class)->addReply($ticket, $this->operator, 'Answer.');
    $id = OutboundEmail::sole()->message_id;
    $resolver = app(ThreadResolver::class);

    $right = $resolver->resolveAnswer(['in_reply_to' => $id], 'GUEST@example.com');
    $viaReferences = $resolver->resolveAnswer(['references' => "<other@x.example> {$id}"], 'guest@example.com');
    $other = $resolver->resolveAnswer(['in_reply_to' => $id], 'someone@example.com');
    $unknown = $resolver->resolveAnswer(['in_reply_to' => '<other@x.example>', 'subject' => $ticket->reference_number], 'guest@example.com');

    expect([$right->exact, $right->ticket?->id])->toBe([true, $ticket->id])
        ->and([$viaReferences->exact, $viaReferences->ticket?->id])->toBe([true, $ticket->id])
        ->and([$other->exact, $other->ticket?->id])->toBe([false, $ticket->id])
        ->and([$unknown->exact, $unknown->ticket])->toBe([false, null]);
});

it('lets only the requester into a guest ticket through the older matching', function (array $mail) {
    $ticket = guestTicket();
    $mail = str_replace('REF', $ticket->reference_number, $mail);
    $resolver = app(ThreadResolver::class);

    expect($resolver->resolve([...$mail, 'from_address' => 'Guest@example.com'])?->id)->toBe($ticket->id)
        ->and($resolver->resolve([...$mail, 'from_address' => 'someone@example.com']))->toBeNull()
        ->and($resolver->resolve($mail))->toBeNull();
})->with([
    'message id' => [['in_reply_to' => '<first@guest.example>']],
    'subject' => [['subject' => 'Re: REF']],
]);

it('counts the daily limit per address and department', function () {
    $this->department->update(['daily_guest_limit' => 2]);
    $elsewhere = Department::factory()->create(['daily_guest_limit' => 2]);
    $limit = app(GuestLimit::class);

    $this->travelTo(now()->subDay(), fn () => guestTicket());
    guestTicket();
    guestTicket(['department_id' => $elsewhere->id]);
    guestTicket(email: 'other@example.com');

    expect($limit->reached($this->department, 'guest@example.com'))->toBeFalse();

    guestTicket()->delete();

    expect($limit->reached($this->department, 'GUEST@example.com'))->toBeTrue()
        ->and($limit->reached($this->department, 'other@example.com'))->toBeFalse()
        ->and($limit->reached($elsewhere, 'guest@example.com'))->toBeFalse();
});

it('confirms a guest ticket once, and once a day when asked', function () {
    $mailer = app(ConfirmationMailer::class);
    $first = guestTicket();

    expect($mailer->sendFor($first))->toBeFalse();

    $this->department->update(['mail_confirmation' => true]);

    expect($mailer->sendFor($first))->toBeTrue()
        ->and($mailer->sendFor($first))->toBeFalse()
        ->and($mailer->sendFor(guestTicket()))->toBeTrue();

    $this->department->update(['confirmation_once_a_day' => true]);

    expect($mailer->sendFor(guestTicket()))->toBeFalse()
        ->and($mailer->sendFor(guestTicket(email: 'other@example.com')))->toBeTrue()
        ->and(mailsSent())->toHaveCount(3)
        ->and(OutboundEmail::orderBy('id')->pluck('message_id')->all())->toBe(array_map(
            fn (Email $mail) => $mail->getHeaders()->get('Message-ID')->getBodyAsString(), mailsSent()
        ))
        ->and(mailsSent()[0]->getTextBody())->not->toContain('question');
});
