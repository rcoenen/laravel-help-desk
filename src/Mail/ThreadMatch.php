<?php

namespace JeffersonGoncalves\HelpDesk\Mail;

use JeffersonGoncalves\HelpDesk\Models\Ticket;

/**
 * What an incoming mail says about the ticket it answers.
 *
 * Exact: it names a mail of ours and comes from the address that mail went to,
 * so it may join the ticket. A ticket that is not exact is only a suggestion:
 * the sender knows the mail, for example because it was forwarded, but is not
 * the person it was sent to.
 */
final readonly class ThreadMatch
{
    public function __construct(
        public ?Ticket $ticket = null,
        public bool $exact = false,
    ) {}
}
