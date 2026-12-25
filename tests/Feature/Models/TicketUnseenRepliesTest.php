<?php

use Illuminate\Support\Facades\DB;
use JeffersonGoncalves\HelpDesk\Enums\CommentType;
use JeffersonGoncalves\HelpDesk\Models\Department;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketComment;
use JeffersonGoncalves\HelpDesk\Tests\TestUser;

beforeEach(function () {
    $this->requester = TestUser::create([
        'name' => 'Requester',
        'email' => 'requester@example.com',
    ]);

    $this->operator = TestUser::create([
        'name' => 'Operator',
        'email' => 'operator@example.com',
    ]);

    $this->department = Department::create([
        'name' => 'Support',
        'slug' => 'support',
        'is_active' => true,
    ]);
});

function makeUnseenTestTicket(array $overrides = []): Ticket
{
    return Ticket::create(array_merge([
        'department_id' => test()->department->id,
        'user_type' => test()->requester->getMorphClass(),
        'user_id' => test()->requester->id,
        'title' => 'Help',
        'description' => 'Need help',
    ], $overrides));
}

function makeUnseenTestComment(Ticket $ticket, array $overrides = []): TicketComment
{
    return TicketComment::create(array_merge([
        'ticket_id' => $ticket->id,
        'author_type' => test()->operator->getMorphClass(),
        'author_id' => test()->operator->id,
        'body' => 'Reply body',
        'type' => CommentType::Reply,
        'is_internal' => false,
    ], $overrides));
}

it('detects unseen replies from others, different morph types, and null authors in one query', function () {
    $noReplies = makeUnseenTestTicket();

    $operatorReply = makeUnseenTestTicket();
    makeUnseenTestComment($operatorReply);

    $differentMorphSameId = makeUnseenTestTicket();
    makeUnseenTestComment($differentMorphSameId, [
        'author_type' => 'other-user-type',
        'author_id' => $this->requester->id,
    ]);

    $noAuthor = makeUnseenTestTicket();
    makeUnseenTestComment($noAuthor, [
        'author_type' => null,
        'author_id' => null,
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $ids = Ticket::query()->withUnseenReplies()->pluck('id')->all();
    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queryCount)->toBe(1)
        ->and($ids)->toEqualCanonicalizing([
            $operatorReply->id,
            $differentMorphSameId->id,
            $noAuthor->id,
        ])
        ->and($noReplies->hasUnseenReply())->toBeFalse()
        ->and($operatorReply->hasUnseenReply())->toBeTrue()
        ->and($differentMorphSameId->hasUnseenReply())->toBeTrue()
        ->and($noAuthor->hasUnseenReply())->toBeTrue();
});

it('ignores own replies, internal notes, and system lines', function () {
    $ticket = makeUnseenTestTicket();

    makeUnseenTestComment($ticket, [
        'author_type' => $this->requester->getMorphClass(),
        'author_id' => $this->requester->id,
    ]);
    makeUnseenTestComment($ticket, [
        'type' => CommentType::Note,
        'is_internal' => true,
    ]);
    makeUnseenTestComment($ticket, [
        'type' => CommentType::Note,
        'is_internal' => false,
    ]);
    makeUnseenTestComment($ticket, [
        'type' => CommentType::Reply,
        'is_internal' => true,
    ]);
    makeUnseenTestComment($ticket, [
        'type' => CommentType::System,
        'is_internal' => false,
        'author_type' => null,
        'author_id' => null,
    ]);

    expect($ticket->hasUnseenReply())->toBeFalse()
        ->and(Ticket::query()->withUnseenReplies()->count())->toBe(0);
});

it('does not count soft-deleted replies as unseen', function () {
    $ticket = makeUnseenTestTicket();
    $comment = makeUnseenTestComment($ticket);

    expect($ticket->hasUnseenReply())->toBeTrue();

    $comment->delete();

    expect($ticket->hasUnseenReply())->toBeFalse()
        ->and(Ticket::query()->withUnseenReplies()->count())->toBe(0);
});

it('never moves the seen marker backwards, even from a stale model instance', function () {
    $ticket = makeUnseenTestTicket();
    $stale = Ticket::query()->findOrFail($ticket->id);

    $first = makeUnseenTestComment($ticket);
    $second = makeUnseenTestComment($ticket);

    $ticket->markSeenByRequester($second);
    $originalSeenAt = $ticket->fresh()->requester_seen_at;

    expect($ticket->requester_seen_comment_id)->toBe($second->id)
        ->and($ticket->hasUnseenReply())->toBeFalse()
        ->and(Ticket::query()->withUnseenReplies()->count())->toBe(0);

    $this->travel(5)->minutes();

    $stale->markSeenByRequester($first);
    $reloaded = $ticket->fresh();

    expect($reloaded->requester_seen_comment_id)->toBe($second->id)
        ->and($reloaded->requester_seen_at?->equalTo($originalSeenAt))->toBeTrue();

    $third = makeUnseenTestComment($ticket);

    expect($reloaded->hasUnseenReply())->toBeTrue()
        ->and(Ticket::query()->withUnseenReplies()->pluck('id')->all())->toBe([$ticket->id]);

    $stale->markSeenByRequester($third);

    expect($ticket->fresh()->requester_seen_comment_id)->toBe($third->id)
        ->and($ticket->fresh()->hasUnseenReply())->toBeFalse();
});

it('marks up to the latest public reply when called with no argument and rejects foreign comments', function () {
    $ticket = makeUnseenTestTicket();
    $otherTicket = makeUnseenTestTicket();
    $foreignComment = makeUnseenTestComment($otherTicket);

    $ticket->markSeenByRequester();
    expect($ticket->fresh()->requester_seen_comment_id)->toBeNull();

    $reply = makeUnseenTestComment($ticket);
    makeUnseenTestComment($ticket, [
        'type' => CommentType::Note,
        'is_internal' => true,
    ]);

    $ticket->markSeenByRequester();

    expect($ticket->requester_seen_comment_id)->toBe($reply->id)
        ->and($ticket->fresh()->requester_seen_comment_id)->toBe($reply->id)
        ->and($ticket->hasUnseenReply())->toBeFalse();

    expect(fn () => $ticket->markSeenByRequester($foreignComment))
        ->toThrow(InvalidArgumentException::class);
});
