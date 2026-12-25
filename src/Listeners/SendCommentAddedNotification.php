<?php

namespace JeffersonGoncalves\HelpDesk\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use JeffersonGoncalves\HelpDesk\Events\CommentAdded;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketComment;
use JeffersonGoncalves\HelpDesk\Models\TicketWatcher;
use JeffersonGoncalves\HelpDesk\Notifications\GuestReplyNotification;
use JeffersonGoncalves\HelpDesk\Notifications\NewCommentNotification;

class SendCommentAddedNotification implements ShouldQueue
{
    /**
     * A worker that is faster than the transaction would not find the comment.
     */
    public bool $afterCommit = true;

    public function handle(CommentAdded $event): void
    {
        if ($event->comment->is_internal) {
            return;
        }

        $ticket = $event->ticket;
        $comment = $event->comment;

        $mailsReplyText = $this->mailsReplyText($ticket, $comment);

        if ($mailsReplyText) {
            $class = config('help-desk.notifications.guest.reply') ?? GuestReplyNotification::class;

            $ticket->notifyRequester(new $class($ticket, $comment));
        }

        if (! config('help-desk.notifications.notify_on.comment_added', true)) {
            return;
        }

        // Notify the ticket owner if the comment is not by them. Compared on
        // the stored keys rather than a loaded model, so this holds even when
        // the requester belongs to another application.
        if (! $mailsReplyText && ! $ticket->isRequesterComment($comment) && ! ($ticket->isFromGuest() && $comment->isNote())) {
            $ticket->notifyRequester(new NewCommentNotification($ticket, $comment));
        }

        // Notify watchers. Only watchers whose model exists here can be eager
        // loaded — instantiating an unknown morph type is fatal.
        $ticket->loadMissing('watchers');

        $watchers = $ticket->watchers
            ->filter(fn (TicketWatcher $pivot): bool => Ticket::morphIsResolvable($pivot->watcher_type));

        $watchers->loadMissing('watcher');

        foreach ($watchers as $watcherPivot) {
            /** @var Model|null $watcher */
            $watcher = $watcherPivot->watcher;
            if ($watcher && method_exists($watcher, 'notify')) {
                if ($comment->author_type !== $watcher->getMorphClass() || $comment->author_id !== $watcher->getKey()) {
                    $watcher->notify(new NewCommentNotification($ticket, $comment));
                }
            }
        }
    }

    /**
     * The department's setting is the only thing that puts text in a mail, and
     * then only a staff reply to a requester who has nowhere else to read it.
     */
    protected function mailsReplyText(Ticket $ticket, TicketComment $comment): bool
    {
        return $ticket->isFromGuest()
            && $comment->isReply()
            && ! $comment->isFromGuest()
            && (bool) $ticket->department()->withTrashed()->first()?->reply_text_in_mail;
    }
}
