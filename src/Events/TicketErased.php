<?php

namespace JeffersonGoncalves\HelpDesk\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * The rows of a ticket are gone for good. Dispatched after the commit and right
 * before its files are erased; those of $batch that fail stay listed in
 * help_desk_pending_file_deletions.
 */
class TicketErased
{
    use Dispatchable;

    public function __construct(
        public readonly int $ticketId,
        public readonly string $referenceNumber,
        public readonly string $batch,
    ) {}
}
