<?php

namespace JeffersonGoncalves\HelpDesk\Contracts;

use JeffersonGoncalves\HelpDesk\Models\InboundEmail;

/**
 * An email driver whose provider reports whether a received mail really came
 * from the address in its From header. Without one nobody is verified.
 *
 * Tag the driver in the container with the name of this interface. To replace
 * a driver of this package, bind its class instead: the first driver with the
 * provider's name is asked.
 */
interface VerifiesSender extends EmailDriver
{
    /**
     * Only what the provider says itself counts, never a header of the mail:
     * the sender can write those.
     */
    public function senderIsVerified(InboundEmail $inboundEmail): bool;
}
