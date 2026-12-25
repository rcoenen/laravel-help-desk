<?php

namespace JeffersonGoncalves\HelpDesk\Concerns;

use Illuminate\Notifications\Messages\MailMessage;
use Symfony\Component\Mime\Email;

/**
 * Flags outgoing notification mail as automated (RFC 3834) so receiving
 * servers suppress vacation responders and other auto-replies.
 */
trait MarksMailAsAutomated
{
    protected function markAsAutomated(MailMessage $message): MailMessage
    {
        return $message->withSymfonyMessage(function (Email $symfonyMessage): void {
            $headers = $symfonyMessage->getHeaders();
            $headers->addTextHeader('Auto-Submitted', 'auto-generated');
            $headers->addTextHeader('X-Auto-Response-Suppress', 'All');
        });
    }
}
