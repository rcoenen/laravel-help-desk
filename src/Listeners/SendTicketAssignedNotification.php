<?php

namespace JeffersonGoncalves\HelpDesk\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use JeffersonGoncalves\HelpDesk\Events\TicketAssigned;
use JeffersonGoncalves\HelpDesk\Notifications\TicketAssignedNotification;

class SendTicketAssignedNotification implements ShouldQueue
{
    /** Nothing is mailed about a ticket whose transaction is rolled back. */
    public bool $afterCommit = true;

    public function handle(TicketAssigned $event): void
    {
        if (! config('help-desk.notifications.notify_on.ticket_assigned', true)) {
            return;
        }

        $assignedTo = $event->assignedTo;

        // Whoever takes a ticket themselves already knows.
        if ($this->isSame($assignedTo, $event->assignedBy)) {
            return;
        }

        if (method_exists($assignedTo, 'notify')) {
            $assignedTo->notify(new TicketAssignedNotification($event->ticket));
        }
    }

    private function isSame(object $assignedTo, ?object $assignedBy): bool
    {
        return $assignedTo instanceof Model
            && $assignedBy instanceof Model
            && $assignedTo->getMorphClass() === $assignedBy->getMorphClass()
            && $assignedTo->getKey() === $assignedBy->getKey();
    }
}
