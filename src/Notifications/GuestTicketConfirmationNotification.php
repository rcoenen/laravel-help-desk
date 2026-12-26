<?php

namespace JeffersonGoncalves\HelpDesk\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use JeffersonGoncalves\HelpDesk\Concerns\MarksMailAsAutomated;
use JeffersonGoncalves\HelpDesk\Events\GuestMailFailed;
use JeffersonGoncalves\HelpDesk\Models\OutboundEmail;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Notifications\Concerns\MailsGuestRequester;
use Throwable;

/**
 * Tells a requester without an account that their message arrived. Repeats
 * nothing they wrote, not even the subject: the sender address is no proof,
 * and this must not carry someone's text to a third person. For a mail of
 * your own, name a Blade view in `help-desk.notifications.guest.confirmation_view`;
 * it receives the `$ticket`. To change more, extend this class, override
 * message() and set `help-desk.notifications.guest.confirmation`.
 */
class GuestTicketConfirmationNotification extends Notification implements ShouldQueue
{
    use MailsGuestRequester, MarksMailAsAutomated, Queueable;

    public function __construct(
        public readonly Ticket $ticket,
    ) {
        $this->prepareGuestMail();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function failed(Throwable $exception): void
    {
        GuestMailFailed::dispatch($this->ticket, OutboundEmail::KIND_CONFIRMATION);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->forGuest($this->markAsAutomated($this->message()), OutboundEmail::KIND_CONFIRMATION);
    }

    protected function message(): MailMessage
    {
        $message = (new MailMessage)
            ->subject(__('help-desk::notifications.guest_confirmation.subject', [
                'reference' => $this->ticket->reference_number,
            ]));

        $view = config('help-desk.notifications.guest.confirmation_view');

        if (is_string($view) && $view !== '') {
            return $message->view($view, ['ticket' => $this->ticket]);
        }

        return $message
            ->greeting(__('help-desk::notifications.guest_confirmation.greeting'))
            ->line(__('help-desk::notifications.guest_confirmation.body'))
            ->line(__('help-desk::notifications.guest_confirmation.reference', [
                'reference' => $this->ticket->reference_number,
            ]));
    }
}
