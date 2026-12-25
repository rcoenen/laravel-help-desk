<?php

namespace JeffersonGoncalves\HelpDesk\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use JeffersonGoncalves\HelpDesk\Contracts\InboundEmailFilter;
use JeffersonGoncalves\HelpDesk\Enums\HistoryAction;
use JeffersonGoncalves\HelpDesk\Enums\TicketStatus;
use JeffersonGoncalves\HelpDesk\Events\InboundEmailMatchedHigherChannel;
use JeffersonGoncalves\HelpDesk\Events\InboundEmailProcessed;
use JeffersonGoncalves\HelpDesk\Events\InboundEmailReceived;
use JeffersonGoncalves\HelpDesk\Exceptions\EmailProcessingException;
use JeffersonGoncalves\HelpDesk\Mail\AutomaticReplyDetector;
use JeffersonGoncalves\HelpDesk\Mail\ChannelResolver;
use JeffersonGoncalves\HelpDesk\Mail\QuotedTextRemover;
use JeffersonGoncalves\HelpDesk\Mail\SenderCheck;
use JeffersonGoncalves\HelpDesk\Mail\SenderCheckResult;
use JeffersonGoncalves\HelpDesk\Mail\ThreadResolver;
use JeffersonGoncalves\HelpDesk\Models\Department;
use JeffersonGoncalves\HelpDesk\Models\EmailChannel;
use JeffersonGoncalves\HelpDesk\Models\InboundEmail;
use JeffersonGoncalves\HelpDesk\Models\InboundMail;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketComment;
use JeffersonGoncalves\HelpDesk\Models\TicketHistory;
use JeffersonGoncalves\HelpDesk\Services\AttachmentService;
use JeffersonGoncalves\HelpDesk\Services\CommentService;
use JeffersonGoncalves\HelpDesk\Services\ConfirmationMailer;
use JeffersonGoncalves\HelpDesk\Services\GuestLimit;
use JeffersonGoncalves\HelpDesk\Services\InboundEmailService;
use JeffersonGoncalves\HelpDesk\Services\InboundMailRegistry;
use JeffersonGoncalves\HelpDesk\Services\TicketService;

class ProcessInboundEmail implements ShouldQueue
{
    public function __construct(
        protected ThreadResolver $threadResolver,
        protected TicketService $ticketService,
        protected CommentService $commentService,
        protected AttachmentService $attachmentService,
        protected InboundMailRegistry $mails,
        protected InboundEmailService $inboundEmailService,
        protected ChannelResolver $channelResolver,
        protected GuestLimit $guestLimit,
        protected ConfirmationMailer $confirmationMailer,
    ) {}

    public function handle(InboundEmailReceived $event): void
    {
        $inboundEmail = $event->inboundEmail;

        if (! $inboundEmail->isPending()) {
            return;
        }

        try {
            // The ticket or reply and the mark "processed" are saved together
            // or not at all, so a retry finds everything or nothing.
            $followUp = $inboundEmail->getConnection()->transaction(function () use ($inboundEmail): ?object {
                $row = InboundEmail::query()->lockForUpdate()->find($inboundEmail->id);

                return $row && $row->isPending() && ! $row->awaitsContent() ? $this->processEmail($row) : null;
            });

            $inboundEmail->refresh();

            if ($followUp) {
                event($followUp);
                $this->confirm($inboundEmail);
            }

            if ($followUp && ! $followUp instanceof InboundEmailProcessed) {
                event(new InboundEmailProcessed($inboundEmail));
            }
        } catch (\Throwable $e) {
            $failed = InboundEmail::whereKey($inboundEmail->id)
                ->where('status', 'pending')
                ->update(['status' => 'failed', 'error_message' => $e->getMessage()]);

            // Saved already: something that listens to it went wrong, and
            // retrying the email would not help.
            if ($failed === 0) {
                report($e);
            }
        }
    }

    /**
     * @return object|null the event to fire once everything is saved
     */
    protected function processEmail(InboundEmail $inboundEmail): ?object
    {
        if ($this->isFiltered($inboundEmail)) {
            $inboundEmail->markIgnored();

            return null;
        }

        $mail = $this->mails->claim($inboundEmail);

        if ($mail?->erased_at !== null) {
            $this->inboundEmailService->erase($inboundEmail);

            return null;
        }

        $ticket = $mail?->processed_at !== null
            ? Ticket::withTrashed()->find($mail->ticket_id)
            : null;

        if ($mail && $ticket) {
            return $this->processSecondCopy($inboundEmail, $mail, $ticket);
        }

        return $this->processFirstCopy($inboundEmail, $mail);
    }

    protected function processFirstCopy(InboundEmail $inboundEmail, ?InboundMail $mail): ?object
    {
        if (blank($inboundEmail->from_address)) {
            $inboundEmail->markFailed(__('help-desk::emails.inbound.no_sender'));

            return null;
        }

        $department = Department::withTrashed()->findOrFail($this->resolveDepartment($inboundEmail));

        if ($department->accepts_guest_mail) {
            return $this->processGuestMail($inboundEmail, $mail, $department);
        }

        $requester = $this->resolveRequester($inboundEmail);

        if (! $requester) {
            $inboundEmail->markFailed(
                __('help-desk::emails.inbound.no_user', ['email' => $inboundEmail->from_address])
            );

            return null;
        }

        $ticket = $this->resolveTicket($inboundEmail, $requester);
        $body = $this->bodyAsHtml($inboundEmail);
        $comment = null;

        if ($ticket) {
            if ($body === '' && empty($inboundEmail->attachments)) {
                $inboundEmail->markIgnored();

                return null;
            }

            $comment = $this->commentService->addReply($ticket, $requester, $body, [
                'email_message_id' => $inboundEmail->message_id,
            ]);
        } else {
            $subject = $inboundEmail->subject ?: 'No Subject';

            $ticket = $this->ticketService->create([
                'title' => $subject,
                'description' => $body !== '' ? $body : e($subject),
                'source' => 'email',
                'email_message_id' => $inboundEmail->message_id,
                'department_id' => $this->resolveDepartment($inboundEmail),
            ], $requester);
        }

        return $this->finish($inboundEmail, $mail, $ticket, $requester, $comment);
    }

    /**
     * A mail to a department that takes mail without an account. The sender is
     * never looked up: an address is no proof of who is writing.
     *
     * It joins a ticket only as an answer to a mail of ours, from the address
     * that mail went to, past the sender check. Anything else opens a ticket of
     * its own, with a note that names the ticket it seems to belong to.
     */
    protected function processGuestMail(InboundEmail $inboundEmail, ?InboundMail $mail, Department $department): ?object
    {
        $from = $inboundEmail->from_address;
        $verified = $this->senderIsVerified($inboundEmail);
        $match = $this->threadResolver->resolveAnswer([
            'in_reply_to' => $inboundEmail->in_reply_to,
            'references' => $inboundEmail->references,
        ], $from);

        if ($match->ticket && $match->exact && $verified && $match->ticket->isFromGuest()
            && ! $this->outranks($inboundEmail, $match->ticket)) {
            $ticket = $match->ticket;
            $body = $this->answerAsHtml($inboundEmail);

            if ($body === '' && empty($inboundEmail->attachments)) {
                $inboundEmail->markIgnored();

                return null;
            }

            $comment = $this->commentService->addGuestReply($ticket, $from, $inboundEmail->from_name, $body, [
                'email_message_id' => $inboundEmail->message_id,
            ]);

            if (! $ticket->isOpen() && $ticket->status->canTransitionTo(TicketStatus::Open)) {
                $this->ticketService->reopen($ticket);
            }

            return $this->finish($inboundEmail, $mail, $ticket, null, $comment);
        }

        if ($inboundEmail->released_at === null && $this->guestLimit->reached($department, $from)) {
            $inboundEmail->markHeld(__('help-desk::emails.inbound.over_limit'));

            return null;
        }

        $subject = $inboundEmail->subject ?: 'No Subject';
        $body = $this->bodyAsHtml($inboundEmail);

        $ticket = $this->ticketService->createForGuest([
            'title' => $subject,
            'description' => $body !== '' ? $body : e($subject),
            'source' => 'email',
            'email_message_id' => $inboundEmail->message_id,
            'department_id' => $department->id,
            'metadata' => ['mail' => [
                'sender_verified' => $verified,
                'automatic' => $this->isAutomatic($inboundEmail),
            ]],
        ], $from, $inboundEmail->from_name);

        if ($match->ticket) {
            $this->noteFor($ticket, 'related_ticket', ['reference' => $match->ticket->reference_number]);
        }

        if (! $verified) {
            $this->noteFor($ticket, 'sender_not_verified');
        }

        return $this->finish($inboundEmail, $mail, $ticket, null, null);
    }

    /** @param array<string, string> $replace */
    protected function noteFor(Ticket $ticket, string $key, array $replace = []): void
    {
        $this->commentService->addSystemComment($ticket, e(__("help-desk::emails.inbound.{$key}", $replace)), ['is_internal' => true]);
    }

    /**
     * Whether the receiving mail server vouches for the sender. Without a
     * server to trust in the config nobody does.
     */
    protected function senderIsVerified(InboundEmail $inboundEmail): bool
    {
        if (config('help-desk.email.inbound.verify_sender', true) === false) {
            return true;
        }

        $trusted = array_values(array_filter((array) config('help-desk.email.inbound.trusted_authserv_ids', [])));

        return SenderCheck::evaluate($inboundEmail->headers ?? [], $inboundEmail->from_address, $trusted) === SenderCheckResult::Passed;
    }

    protected function isAutomatic(InboundEmail $inboundEmail): bool
    {
        return AutomaticReplyDetector::isAutomatic($inboundEmail->headers ?? [], $inboundEmail->from_address);
    }

    /**
     * Whether the mail also names a channel that goes before the one its
     * ticket is in.
     */
    protected function outranks(InboundEmail $inboundEmail, Ticket $ticket): bool
    {
        $channel = $this->channelResolver->resolve($inboundEmail->namedAddresses());

        return $channel !== null
            && $channel->department_id !== $ticket->department_id
            && $channel->priority > (EmailChannel::where('department_id', $ticket->department_id)->max('priority') ?? 0);
    }

    /**
     * Confirms a new ticket of a guest by mail, when the department asks for
     * it. Never to an automatic sender or one that was not verified.
     */
    protected function confirm(InboundEmail $inboundEmail): void
    {
        $ticket = $inboundEmail->comment_id === null ? $inboundEmail->ticket : null;
        $facts = $ticket?->metadata['mail'] ?? null;

        if ($ticket?->isFromGuest() && ($facts['sender_verified'] ?? false) && ! ($facts['automatic'] ?? true)) {
            $this->confirmationMailer->sendFor($ticket);
        }
    }

    protected function finish(InboundEmail $inboundEmail, ?InboundMail $mail, Ticket $ticket, ?Model $requester, ?TicketComment $comment): InboundEmailProcessed
    {
        $this->attachFiles($inboundEmail, $ticket, $requester, $comment);

        $mail?->update([
            'email_channel_id' => $inboundEmail->email_channel_id,
            'ticket_id' => $ticket->id,
            'comment_id' => $comment?->id,
            'opened_ticket' => $comment === null,
            'received_at' => $inboundEmail->received_at,
            'processed_at' => now(),
        ]);

        $inboundEmail->markProcessed($ticket->id, $comment?->id);

        return new InboundEmailProcessed($inboundEmail);
    }

    /**
     * Another copy of this email is on a ticket already. It makes no second
     * one, but its channel may outrank that of the first copy.
     */
    protected function processSecondCopy(InboundEmail $inboundEmail, InboundMail $mail, Ticket $ticket): object
    {
        $channel = $inboundEmail->emailChannel;
        $outranks = $channel && $channel->priority > ($mail->emailChannel->priority ?? PHP_INT_MIN);
        $comment = $mail->comment;

        if ($outranks && $mail->opened_ticket && $channel->department_id) {
            $this->moveTicket($ticket, $channel->department_id);
        }

        $mail->update([
            'email_channel_id' => $outranks ? $channel->id : $mail->email_channel_id,
            'received_at' => collect([$mail->received_at, $inboundEmail->received_at])->filter()->min(),
        ]);

        $inboundEmail->markProcessed($ticket->id, $mail->comment_id);
        $this->attachmentService->deleteUnusedInbound($inboundEmail);

        return $outranks && ! $mail->opened_ticket
            ? new InboundEmailMatchedHigherChannel($inboundEmail, $mail, $channel, $ticket, $comment)
            : new InboundEmailProcessed($inboundEmail);
    }

    protected function moveTicket(Ticket $ticket, int $departmentId): void
    {
        $from = $ticket->department_id;

        if ($from === $departmentId) {
            return;
        }

        // A category belongs to one department, so it does not come along.
        $this->ticketService->update($ticket, ['department_id' => $departmentId, 'category_id' => null]);

        TicketHistory::create([
            'ticket_id' => $ticket->id,
            'action' => HistoryAction::DepartmentChanged,
            'field' => 'department_id',
            'old_value' => $from,
            'new_value' => $departmentId,
            'description' => 'Department changed: the email also arrived on a channel with a higher priority.',
        ]);
    }

    /**
     * Files were fetched and stored before; here they get their ticket. One
     * that was refused is noted for the operators, so nobody waits for it.
     */
    protected function attachFiles(InboundEmail $inboundEmail, Ticket $ticket, ?Model $requester, ?TicketComment $comment): void
    {
        foreach ($inboundEmail->attachments ?? [] as $file) {
            if (isset($file['refused'])) {
                $this->commentService->addSystemComment($ticket, e(__(
                    'help-desk::emails.inbound.attachment_'.$file['refused'].'_refused',
                    ['name' => $file['name']],
                )), ['is_internal' => true]);

                continue;
            }

            if (isset($file['disk'], $file['path'])) {
                $this->attachmentService->attachStored(
                    $ticket, $file['disk'], $file['path'], $file['name'], $file['mime_type'], $file['size'], $requester, $comment,
                );
            }
        }
    }

    protected function isFiltered(InboundEmail $inboundEmail): bool
    {
        foreach ((array) config('help-desk.email.inbound.filters', []) as $class) {
            $filter = app($class);

            if (! $filter instanceof InboundEmailFilter) {
                throw new EmailProcessingException("{$class} does not implement ".InboundEmailFilter::class.'.');
            }

            if ($filter->handles($inboundEmail)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Who the email is from.
     */
    protected function resolveRequester(InboundEmail $inboundEmail): ?Model
    {
        $userModel = config('help-desk.models.user');

        return $userModel::where('email', $inboundEmail->from_address)->first();
    }

    /**
     * The ticket the email is an answer in, or null when it opens a new one.
     */
    protected function resolveTicket(InboundEmail $inboundEmail, ?Model $requester): ?Ticket
    {
        return $this->threadResolver->resolve([
            'in_reply_to' => $inboundEmail->in_reply_to,
            'references' => $inboundEmail->references,
            'subject' => $inboundEmail->subject,
            'from_address' => $inboundEmail->from_address,
        ]);
    }

    /**
     * The plain text to keep on the ticket.
     */
    protected function cleanBody(InboundEmail $inboundEmail): string
    {
        return $this->plainText($inboundEmail);
    }

    /**
     * An answer without the older messages mail programs quote below it. They
     * are on the ticket already.
     */
    protected function answerAsHtml(InboundEmail $inboundEmail): string
    {
        $text = $this->plainText($inboundEmail);
        $answer = trim(QuotedTextRemover::strip($text));

        return nl2br(e($answer !== '' ? $answer : $text), false);
    }

    protected function plainText(InboundEmail $inboundEmail): string
    {
        return trim(filled($inboundEmail->text_body)
            ? $inboundEmail->text_body
            : html_entity_decode(strip_tags($inboundEmail->html_body ?? ''), ENT_QUOTES | ENT_HTML5));
    }

    /**
     * An email body is untrusted input that ends up rendered as HTML. Reduce it
     * to plain text, escape it and keep its line breaks, so nothing the sender
     * wrote is ever stored as markup.
     */
    protected function bodyAsHtml(InboundEmail $inboundEmail): string
    {
        $text = trim($this->cleanBody($inboundEmail));

        // Cleaning that leaves nothing took away what the sender wrote.
        return nl2br(e($text !== '' ? $text : $this->plainText($inboundEmail)), false);
    }

    protected function resolveDepartment(InboundEmail $inboundEmail): int
    {
        $channel = $inboundEmail->emailChannel
            ?? $this->channelResolver->resolve($inboundEmail->namedAddresses());

        if ($channel?->department_id) {
            return $channel->department_id;
        }

        $fallback = config('help-desk.email.inbound.fallback_department');

        // Someone chose this department, so another one is not a substitute.
        if (filled($fallback)) {
            return Department::where('slug', $fallback)->value('id')
                ?? throw new EmailProcessingException(__('help-desk::emails.inbound.no_fallback_department', ['slug' => $fallback]));
        }

        $department = Department::where('is_active', true)
            ->orderBy('sort_order')
            ->first();

        if (! $department) {
            throw new EmailProcessingException('No active department found to assign the ticket.');
        }

        return $department->id;
    }
}
