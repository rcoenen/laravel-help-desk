<?php

namespace JeffersonGoncalves\HelpDesk\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;
use JeffersonGoncalves\HelpDesk\Events\GuestMailFailed;
use JeffersonGoncalves\HelpDesk\Mail\ReplyText;
use JeffersonGoncalves\HelpDesk\Models\OutboundEmail;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketComment;
use JeffersonGoncalves\HelpDesk\Notifications\Concerns\MailsGuestRequester;
use RuntimeException;
use Throwable;

/**
 * A staff reply, with its text and files, to a requester without an account. Only used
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
        $this->prepareGuestMail();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Checked again when the queue gets to it: this mail carries the text, and
     * the reply or its ticket may be deleted between two tries.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $this->comment->isReply()
            && ! $this->comment->isInternal()
            && ! $this->comment->trashed()
            && ! $this->ticket->trashed()
            && $this->isForGuest($notifiable);
    }

    public function failed(Throwable $exception): void
    {
        GuestMailFailed::dispatch($this->ticket, OutboundEmail::KIND_REPLY, $this->comment);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->forGuest($this->withFiles($this->message()), OutboundEmail::KIND_REPLY, $this->comment);
    }

    /**
     * The requester has nowhere else to get the files. One that is missing
     * fails the mail, so that the queue tries again and reports it, instead of
     * sending a reply that mentions a file it does not carry.
     */
    protected function withFiles(MailMessage $message): MailMessage
    {
        foreach ($this->comment->attachments()->orderBy('id')->get() as $attachment) {
            $contents = Storage::disk($attachment->disk)->get($attachment->file_path);

            if ($contents === null) {
                throw new RuntimeException("The file of attachment [{$attachment->uuid}] is not on disk {$attachment->disk}.");
            }

            $message->attachData($contents, $attachment->file_name, ['mime' => $attachment->mime_type]);
        }

        return $message;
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
