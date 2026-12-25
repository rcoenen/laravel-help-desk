<?php

namespace JeffersonGoncalves\HelpDesk\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use JeffersonGoncalves\HelpDesk\Events\TicketCreated;
use JeffersonGoncalves\HelpDesk\Notifications\TicketCreatedNotification;

class SendTicketCreatedNotification implements ShouldQueue
{
    /** Nothing is mailed about a ticket whose transaction is rolled back. */
    public bool $afterCommit = true;

    public function handle(TicketCreated $event): void
    {
        if (! config('help-desk.notifications.notify_on.ticket_created', true)) {
            return;
        }

        // A guest's address is no proof that they wrote. ConfirmationMailer
        // answers them, once the mail processing has checked the sender.
        if ($event->ticket->isFromGuest()) {
            return;
        }

        $event->ticket->notifyRequester(new TicketCreatedNotification($event->ticket));
    }
}
