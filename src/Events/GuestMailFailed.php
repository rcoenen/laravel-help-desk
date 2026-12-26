<?php

namespace JeffersonGoncalves\HelpDesk\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketComment;

/**
 * A mail to a requester without an account was tried as often as allowed and
 * is not sent. They have nowhere else to read it, and nothing tries it again.
 */
class GuestMailFailed
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  string  $kind  one of the KIND_ constants of OutboundEmail
     * @param  TicketComment|null  $comment  the reply that was in the mail
     */
    public function __construct(
        public readonly Ticket $ticket,
        public readonly string $kind,
        public readonly ?TicketComment $comment = null,
    ) {}
}
