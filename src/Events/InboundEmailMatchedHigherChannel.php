<?php

namespace JeffersonGoncalves\HelpDesk\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use JeffersonGoncalves\HelpDesk\Models\EmailChannel;
use JeffersonGoncalves\HelpDesk\Models\InboundEmail;
use JeffersonGoncalves\HelpDesk\Models\InboundMail;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketComment;

/**
 * A second copy of an email arrived on a channel with a higher priority, after
 * the first copy had become a reply on an existing ticket. The rest of that
 * ticket may not belong there, so the package leaves the choice to you.
 */
class InboundEmailMatchedHigherChannel
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly InboundEmail $inboundEmail,
        public readonly InboundMail $mail,
        public readonly EmailChannel $channel,
        public readonly Ticket $ticket,
        public readonly ?TicketComment $comment,
    ) {}
}
