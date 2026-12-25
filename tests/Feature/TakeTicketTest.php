<?php

use Illuminate\Support\Facades\Event;
use JeffersonGoncalves\HelpDesk\Enums\HistoryAction;
use JeffersonGoncalves\HelpDesk\Events\TicketAssigned;
use JeffersonGoncalves\HelpDesk\Exceptions\UnauthorizedOperatorException;
use JeffersonGoncalves\HelpDesk\Listeners\LogTicketHistory;
use JeffersonGoncalves\HelpDesk\Models\Department;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Services\CommentService;
use JeffersonGoncalves\HelpDesk\Services\TicketService;
use JeffersonGoncalves\HelpDesk\Tests\TestUser;

beforeEach(function () {
    $this->tickets = app(TicketService::class);
    $this->comments = app(CommentService::class);
    $this->requester = TestUser::create(['name' => 'Requester', 'email' => 'requester@example.com']);
    $this->first = TestUser::create(['name' => 'Alice', 'email' => 'alice@example.com']);
    $this->second = TestUser::create(['name' => 'Bob', 'email' => 'bob@example.com']);
    $this->department = Department::factory()->create();
});

function makeTakeableTicket(Department $department, TestUser $requester): Ticket
{
    return Ticket::factory()->create([
        'department_id' => $department->id,
        'user_type' => $requester->getMorphClass(),
        'user_id' => $requester->id,
        'assigned_to_type' => null,
        'assigned_to_id' => null,
    ]);
}

it('lets only the first operator take an unassigned ticket', function () {
    Event::subscribe(LogTicketHistory::class);
    Event::fake([TicketAssigned::class]);

    $ticket = makeTakeableTicket($this->department, $this->requester);

    expect($this->tickets->take($ticket, $this->first))->toBeTrue()
        ->and($this->tickets->take($ticket, $this->second))->toBeFalse();

    $fresh = $ticket->fresh();

    expect($fresh->assigned_to_id)->toBe($this->first->id)
        ->and($fresh->assigned_to_type)->toBe($this->first->getMorphClass());

    Event::assertDispatchedTimes(TicketAssigned::class, 1);
    Event::assertDispatched(TicketAssigned::class, fn (TicketAssigned $event) => $event->assignedTo->is($this->first)
        && $event->assignedBy?->is($this->first));
});

it('logs ticket history on a successful take and not on a failed one', function () {
    Event::subscribe(LogTicketHistory::class);

    $ticket = makeTakeableTicket($this->department, $this->requester);

    expect($this->tickets->take($ticket, $this->first))->toBeTrue()
        ->and($this->tickets->take($ticket, $this->second))->toBeFalse();

    $entries = $ticket->history()->where('action', HistoryAction::Assigned)->get();

    expect($entries)->toHaveCount(1)
        ->and($entries->first()->new_value)->toBe((string) $this->first->id)
        ->and($entries->first()->performer_id)->toBe($this->first->id);
});

it('records the previous and new owner in history on take over', function () {
    $ticket = makeTakeableTicket($this->department, $this->requester);
    $this->tickets->take($ticket, $this->first);

    $this->tickets->takeOver($ticket, $this->second);
    $this->tickets->takeOver($ticket, $this->second);

    $fresh = $ticket->fresh();
    $entries = $fresh->history()->where('action', HistoryAction::Assigned)->get();

    expect($fresh->assigned_to_id)->toBe($this->second->id)
        ->and($entries)->toHaveCount(1)
        ->and($entries->first()->old_value)->toBe((string) $this->first->id)
        ->and($entries->first()->new_value)->toBe((string) $this->second->id)
        ->and($entries->first()->performer_id)->toBe($this->second->id)
        ->and($entries->first()->metadata['previous_assignee']['name'])->toBe('Alice')
        ->and($entries->first()->metadata['performer']['name'])->toBe('Bob');
});

it('refuses a public reply from a non-owner when only_owner_replies is enabled', function () {
    $this->department->update(['only_owner_replies' => true]);
    $ticket = makeTakeableTicket($this->department, $this->requester);

    expect($ticket->canBeAnsweredBy($this->second))->toBeFalse();
    expect(fn () => $this->comments->addReply($ticket, $this->second, 'Before take'))
        ->toThrow(UnauthorizedOperatorException::class);

    $this->tickets->take($ticket, $this->first);

    expect($ticket->canBeAnsweredBy($this->second))->toBeFalse();
    expect(fn () => $this->comments->addReply($ticket, $this->second, 'Not mine'))
        ->toThrow(UnauthorizedOperatorException::class);
});

it('allows the owner, internal notes, and the requester when only_owner_replies is enabled', function () {
    $this->department->update(['only_owner_replies' => true]);
    $ticket = makeTakeableTicket($this->department, $this->requester);
    $this->tickets->take($ticket, $this->first);

    expect($ticket->canBeAnsweredBy($this->first))->toBeTrue()
        ->and($ticket->canBeAnsweredBy($this->requester))->toBeTrue();

    expect($this->comments->addReply($ticket, $this->first, 'Owner reply')->body)->toBe('Owner reply')
        ->and($this->comments->addNote($ticket, $this->second, 'Internal note')->is_internal)->toBeTrue()
        ->and($this->comments->addReply($ticket, $this->second, 'Internal reply', ['is_internal' => true])->is_internal)->toBeTrue()
        ->and($this->comments->addReply($ticket, $this->requester, 'Requester reply', ['email_message_id' => '<reply@example.com>'])->body)->toBe('Requester reply');
});

it('keeps replies unrestricted when only_owner_replies is off', function () {
    $ticket = makeTakeableTicket($this->department, $this->requester);
    $this->tickets->take($ticket, $this->first);

    expect($this->department->fresh()->only_owner_replies)->toBeFalse()
        ->and($ticket->canBeAnsweredBy($this->second))->toBeTrue()
        ->and($this->comments->addReply($ticket, $this->second, 'Anyone can reply')->body)->toBe('Anyone can reply');
});

it('runs an application\'s own rules on saving a ticket when it is taken', function () {
    $ticket = makeTakeableTicket($this->department, $this->requester);

    Ticket::saving(function (Ticket $saving): void {
        if ($saving->isDirty('assigned_to_id')) {
            throw new DomainException('not allowed');
        }
    });

    expect(fn () => $this->tickets->take($ticket, $this->first))->toThrow(DomainException::class)
        ->and(fn () => $this->tickets->takeOver($ticket, $this->first))->toThrow(DomainException::class)
        ->and($ticket->fresh()->assigned_to_id)->toBeNull();
});
