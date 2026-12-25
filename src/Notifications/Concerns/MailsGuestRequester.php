<?php

namespace JeffersonGoncalves\HelpDesk\Notifications\Concerns;

use Illuminate\Notifications\Messages\MailMessage;
use JeffersonGoncalves\HelpDesk\Models\OutboundEmail;
use JeffersonGoncalves\HelpDesk\Models\TicketComment;
use Symfony\Component\Mime\Email;

/**
 * For a notification with a `$ticket`: the parts of a mail to a requester
 * without an account. They can only answer by mail, so each mail comes from
 * the department's address and is recorded under its Message-ID.
 */
trait MailsGuestRequester
{
    /**
     * Kept on the notification so a retried job sends the same mail again
     * instead of a second one.
     */
    public ?string $messageId = null;

    protected function isForGuest(object $notifiable): bool
    {
        return $this->ticket->isFromGuest() && $this->ticket->isRequester($notifiable);
    }

    protected function forGuest(MailMessage $message, string $kind, ?TicketComment $comment = null): MailMessage
    {
        $department = $this->ticket->department()->withTrashed()->first();

        if (filled($department?->mail_from_address)) {
            $message->from($department->mail_from_address, $department->mail_from_name);
        }

        // Recorded here and not while the message is built: this runs right
        // before the mail is handed over, and when it fails nothing is sent.
        return $message->withSymfonyMessage(function (Email $email) use ($kind, $comment): void {
            $this->messageId ??= OutboundEmail::newMessageId(
                ($email->getFrom()[0] ?? null)?->getAddress() ?? ''
            );

            OutboundEmail::query()->firstOrCreate(['message_id' => $this->messageId], [
                'ticket_id' => $this->ticket->id,
                'comment_id' => $comment?->id,
                'to_address' => ($email->getTo()[0] ?? null)?->getAddress() ?? (string) $this->ticket->requesterEmail(),
                'kind' => $kind,
            ]);

            $headers = $email->getHeaders();
            $headers->addIdHeader('Message-ID', trim($this->messageId, '<>'));
            $headers->addTextHeader('X-HelpDesk-Ticket-Ref', $this->ticket->reference_number);

            $received = $this->ticket->requesterMessageIds();

            if ($received !== []) {
                $headers->addTextHeader('In-Reply-To', $received[array_key_last($received)]);
                $headers->addTextHeader('References', implode(' ', $received));
            }
        });
    }
}
