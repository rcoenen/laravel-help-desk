<?php

namespace JeffersonGoncalves\HelpDesk\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JeffersonGoncalves\HelpDesk\Contracts\CommentRepository;
use JeffersonGoncalves\HelpDesk\Enums\CommentType;
use JeffersonGoncalves\HelpDesk\Events\CommentAdded;
use JeffersonGoncalves\HelpDesk\Exceptions\UnauthorizedOperatorException;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketComment;

class CommentService implements CommentRepository
{
    public function __construct(
        protected AttachmentService $attachmentService,
    ) {}

    public function addReply(Ticket $ticket, Model $author, string $body, array $options = []): TicketComment
    {
        return $this->addComment($ticket, $author, $body, CommentType::Reply, $options);
    }

    /**
     * A public reply from someone known by email address only.
     *
     * @param  array<string, mixed>  $attributes  `email_message_id`, `is_internal` and `metadata`, as for addReply().
     */
    public function addGuestReply(Ticket $ticket, string $email, ?string $name, string $body, array $attributes = []): TicketComment
    {
        if (! filled($email)) {
            throw new InvalidArgumentException('A guest reply needs an email address.');
        }

        if (! empty($attributes['attachments'])) {
            throw new InvalidArgumentException('An attachment needs an uploader with an account, so a guest reply cannot carry one.');
        }

        $name = filled($name) ? Str::limit(trim($name), 255, '') : null;

        return $ticket->getConnection()->transaction(function () use ($ticket, $email, $name, $body, $attributes) {
            $ticket->lockedCopy();

            $comment = $ticket->comments()->create([
                'author_type' => null,
                'author_id' => null,
                'author_email' => $email,
                'author_name' => $name,
                'body' => $body,
                'type' => CommentType::Reply,
                'is_internal' => $attributes['is_internal'] ?? false,
                'email_message_id' => $attributes['email_message_id'] ?? null,
                'metadata' => array_merge($attributes['metadata'] ?? [], [
                    'author' => array_filter(['name' => $name, 'email' => mb_strtolower(trim($email))]),
                ]),
            ]);

            $ticket->update(['last_replied_at' => now()]);

            event(new CommentAdded($ticket, $comment));

            return $comment;
        });
    }

    public function addNote(Ticket $ticket, Model $author, string $body, array $options = []): TicketComment
    {
        return $this->addComment($ticket, $author, $body, CommentType::Note, array_merge($options, ['is_internal' => true]));
    }

    public function addSystemComment(Ticket $ticket, string $body, array $options = []): TicketComment
    {
        return DB::transaction(function () use ($ticket, $body, $options) {
            $comment = $ticket->comments()->create([
                'author_type' => null,
                'author_id' => null,
                'body' => $body,
                'type' => CommentType::System,
                'is_internal' => $options['is_internal'] ?? false,
                'email_message_id' => $options['email_message_id'] ?? null,
                'metadata' => $options['metadata'] ?? null,
            ]);

            return $comment;
        });
    }

    public function addComment(Ticket $ticket, Model $author, string $body, CommentType $type, array $options = []): TicketComment
    {
        return $ticket->getConnection()->transaction(function () use ($ticket, $author, $body, $type, $options) {
            $current = $ticket->lockedCopy();

            if (! ($options['is_internal'] ?? false) && ! $current->canBeAnsweredBy($author)) {
                throw UnauthorizedOperatorException::notOwner($ticket->id);
            }

            $comment = $ticket->comments()->create([
                'author_type' => $author->getMorphClass(),
                'author_id' => $author->getKey(),
                'body' => $body,
                'type' => $type,
                'is_internal' => $options['is_internal'] ?? false,
                'email_message_id' => $options['email_message_id'] ?? null,
                'metadata' => array_merge($options['metadata'] ?? [], [
                    'author' => TicketComment::snapshotOf($author),
                ]),
            ]);

            if (! empty($options['attachments'])) {
                foreach ($options['attachments'] as $file) {
                    $this->attachmentService->store($ticket, $file, $author, $comment);
                }
            }

            $ticket->update(['last_replied_at' => now()]);

            event(new CommentAdded($ticket, $comment));

            return $comment->load('attachments');
        });
    }

    public function delete(TicketComment $comment): bool
    {
        return $comment->delete();
    }
}
