<?php

namespace JeffersonGoncalves\HelpDesk\Contracts;

use JeffersonGoncalves\HelpDesk\Models\InboundEmail;

interface InboundEmailFilter
{
    /**
     * Look at an email before it becomes a ticket or a reply. True means it is
     * dealt with: it is marked ignored and nothing else happens.
     *
     * Runs inside the transaction that processes the email.
     */
    public function handles(InboundEmail $inboundEmail): bool;
}
