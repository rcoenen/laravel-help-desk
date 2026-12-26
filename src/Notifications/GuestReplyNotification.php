<?php

namespace JeffersonGoncalves\HelpDesk\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use JeffersonGoncalves\HelpDesk\Mail\ReplyText;
use JeffersonGoncalves\HelpDesk\Models\OutboundEmail;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketComment;
use JeffersonGoncalves\HelpDesk\Notifications\Concerns\MailsGuestRequester;

/**
 * A staff reply, with its text, to a requester without an account. Only used
 * for a department with `reply_text_in_mail`. For a mail of your own, name a
 * Blade view in `help-desk.notifications.guest.reply_view`; it receives the
 * `$ticket`, the `$comment` and `$text`, the reply as plain text, which the
 * view has to escape. To change more, extend this class, override message()
 * and set `help-desk.notifications.guest.reply`.
 */
class GuestReplyNotification extends Notification implements ShouldQueue
{
    use MailsGuestRequester, Queueable;

    public function __construct(
        public readonly Ticket $ticket,
        public readonly TicketComment $comment,
    ) {
        $this->queue = config('help-desk.notifications.queue', 'default');
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Checked again when the queue gets to it: this mail carries the text.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $this->comment->isReply()
            && ! $this->comment->isInternal()
            && $this->isForGuest($notifiable);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->forGuest($this->message(), OutboundEmail::KIND_REPLY, $this->comment);
    }

    protected function message(): MailMessage
    {
        $message = (new MailMessage)->subject($this->subject());

        $view = config('help-desk.notifications.guest.reply_view');

        if (is_string($view) && $view !== '') {
            return $message->view($view, [
                'ticket' => $this->ticket,
                'comment' => $this->comment,
                'text' => ReplyText::fromHtml($this->comment->body),
            ]);
        }

        return $message
            ->greeting(__('help-desk::notifications.guest_reply.greeting'))
            ->line(ReplyText::asMailLine($this->comment->body))
            ->line(__('help-desk::notifications.guest_reply.reference', [
                'reference' => $this->ticket->reference_number,
            ]));
    }

    protected function subject(): string
    {
        return __('help-desk::notifications.guest_reply.subject', [
            'title' => trim((string) preg_replace('/^\s*(re\s*:\s*)+/i', '', $this->ticket->title)),
            'reference' => $this->ticket->reference_number,
        ]);
    }
}
