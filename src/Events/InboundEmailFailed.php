<?php

namespace JeffersonGoncalves\HelpDesk\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use JeffersonGoncalves\HelpDesk\Models\InboundEmail;

/**
 * An email was tried as often as allowed and is still not processed. Nothing
 * tries it again.
 */
class InboundEmailFailed
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly InboundEmail $inboundEmail,
    ) {}
}
