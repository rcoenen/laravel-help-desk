<?php

namespace JeffersonGoncalves\HelpDesk\Services;

use JeffersonGoncalves\HelpDesk\Events\InboundEmailMatchedHigherChannel;
use JeffersonGoncalves\HelpDesk\Events\InboundEmailProcessed;
use JeffersonGoncalves\HelpDesk\Models\InboundEmail;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use Throwable;

/**
 * What has to happen after an inbound email is on a ticket: the events for the
 * application and the confirmation to a guest. The steps are saved together
 * with the ticket, so a worker that stops halfway leaves them to be retried by
 * help-desk:recover-inbound.
 */
class InboundFollowUp
{
    protected const HIGHER_CHANNEL = 'higher_channel';

    protected const CONFIRMATION = 'confirmation';

    protected const PROCESSED = 'processed';

    public function __construct(
        protected ConfirmationMailer $confirmationMailer,
        protected InboundEmailService $inboundEmailService,
    ) {}

    /** Call it in the transaction that marks the email processed. */
    public function save(InboundEmail $inboundEmail, bool $matchedHigherChannel): void
    {
        $inboundEmail->update([
            'follow_up' => $matchedHigherChannel
                ? [self::HIGHER_CHANNEL, self::CONFIRMATION, self::PROCESSED]
                : [self::PROCESSED, self::CONFIRMATION],
            'attempts' => 0,
            // Not before the worker that saved this had its time to finish.
            'next_attempt_at' => $this->inboundEmailService->nextAttemptAt(0),
        ]);
    }

    /**
     * Take the steps that are left. One that fails stays on the row and does
     * not stop the others. A step runs again when a worker stops between taking
     * it and saving that, so a listener has to bear a repeat.
     */
    public function run(InboundEmail $inboundEmail): void
    {
        $left = $inboundEmail->refresh()->follow_up ?? [];

        foreach ($left as $step) {
            try {
                $error = $this->take($step, $inboundEmail) ? null : 'The confirmation is not sent yet.';
            } catch (Throwable $e) {
                report($e);
                $error = $e->getMessage();
            }

            if ($error === null) {
                $left = array_values(array_diff($left, [$step]));
            }

            // Not on a row that was erased in the meantime.
            InboundEmail::whereKey($inboundEmail->id)->whereNull('erased_at')->update([
                'follow_up' => $left === [] ? null : json_encode($left),
                'error_message' => $left === [] ? null : ($error ?? $inboundEmail->error_message),
            ]);

            $inboundEmail->refresh();
        }
    }

    /** @return bool Whether the step is done. */
    protected function take(string $step, InboundEmail $inboundEmail): bool
    {
        if ($step === self::CONFIRMATION) {
            return $this->confirm($inboundEmail);
        }

        $event = $step === self::HIGHER_CHANNEL
            ? $this->higherChannelEvent($inboundEmail)
            : new InboundEmailProcessed($inboundEmail);

        if ($event !== null) {
            event($event);
        }

        return true;
    }

    protected function higherChannelEvent(InboundEmail $inboundEmail): ?InboundEmailMatchedHigherChannel
    {
        $mail = $inboundEmail->mail;
        $channel = $inboundEmail->emailChannel;
        $ticket = Ticket::withTrashed()->find($inboundEmail->ticket_id);

        // Gone since: there is nothing left to choose about.
        return $mail && $channel && $ticket
            ? new InboundEmailMatchedHigherChannel($inboundEmail, $mail, $channel, $ticket, $mail->comment)
            : null;
    }

    /**
     * Confirms a new ticket of a guest by mail, when the department asks for
     * it. Never to an automatic sender or one that was not verified.
     */
    protected function confirm(InboundEmail $inboundEmail): bool
    {
        $ticket = $inboundEmail->comment_id === null ? $inboundEmail->ticket : null;
        $facts = $ticket?->metadata['mail'] ?? null;

        if (! $ticket?->isFromGuest() || ! ($facts['sender_verified'] ?? false) || ($facts['automatic'] ?? true)) {
            return true;
        }

        return $this->confirmationMailer->sendFor($ticket) || ! $this->confirmationMailer->isUnfinished($ticket);
    }
}
