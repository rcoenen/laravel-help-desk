<?php

namespace JeffersonGoncalves\HelpDesk\Services;

use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use JeffersonGoncalves\HelpDesk\Models\Department;
use JeffersonGoncalves\HelpDesk\Models\OutboundEmail;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Notifications\GuestTicketConfirmationNotification;

class ConfirmationMailer
{
    /** How long a confirmation that was recorded may take to be handed over. */
    protected const HANDOVER_MINUTES = 5;

    /**
     * Confirms a new guest ticket by mail, when its department has
     * `mail_confirmation`. At most once per ticket, and with
     * `confirmation_once_a_day` at most once a day per address and department.
     *
     * Not wired to an event on purpose. Whoever processes the mail knows
     * whether it was an automatic reply or a forged sender, and calls this
     * only when it was neither.
     *
     * @return bool Whether a confirmation is on its way because of this call.
     */
    public function sendFor(Ticket $ticket): bool
    {
        if (! $ticket->isFromGuest()) {
            return false;
        }

        $confirmation = $this->claim($ticket);

        if ($confirmation === null) {
            return false;
        }

        $class = config('help-desk.notifications.guest.confirmation') ?? GuestTicketConfirmationNotification::class;

        /** @var GuestTicketConfirmationNotification $notification */
        $notification = new $class($ticket);
        $notification->messageId = $confirmation->message_id;

        $ticket->notifyRequester($notification);
        $confirmation->update(['dispatched_at' => now()]);

        return true;
    }

    /**
     * Whether a confirmation was recorded but never handed over, or is being
     * handed over right now. Calling sendFor() again finishes it.
     */
    public function isUnfinished(Ticket $ticket): bool
    {
        return (bool) $ticket->department()->value('mail_confirmation')
            && $this->confirmations()->where('ticket_id', $ticket->id)->whereNull('dispatched_at')->exists();
    }

    /** @return Builder<OutboundEmail> */
    protected function confirmations(): Builder
    {
        return OutboundEmail::query()->where('kind', OutboundEmail::KIND_CONFIRMATION);
    }

    /**
     * Records the mail before it is queued, under a lock on the department, so
     * two workers cannot both conclude that none was sent yet. One that was
     * recorded but not handed over is taken up again, under its own Message-ID.
     */
    protected function claim(Ticket $ticket): ?OutboundEmail
    {
        $class = config('help-desk.notifications.guest.confirmation') ?? GuestTicketConfirmationNotification::class;

        if (! is_string($class) || ! is_a($class, GuestTicketConfirmationNotification::class, true)) {
            throw new InvalidArgumentException(
                'help-desk.notifications.guest.confirmation must extend '.GuestTicketConfirmationNotification::class.'.'
            );
        }

        return $ticket->getConnection()->transaction(function () use ($ticket): ?OutboundEmail {
            $department = Department::query()->lockForUpdate()->find($ticket->department_id);

            if (! $department instanceof Department || ! $department->mail_confirmation) {
                return null;
            }

            $earlier = $this->confirmations()->where('ticket_id', $ticket->id)->first();

            if ($earlier) {
                if ($earlier->dispatched_at !== null || $earlier->updated_at?->gt(now()->subMinutes(self::HANDOVER_MINUTES))) {
                    return null;
                }

                $earlier->touch();

                return $earlier;
            }

            $email = mb_strtolower((string) $ticket->requesterEmail());

            if ($department->confirmation_once_a_day && $this->confirmations()
                ->where('to_address', $email)
                ->where('created_at', '>=', now()->startOfDay())
                ->whereIn('ticket_id', Ticket::withTrashed()->where('department_id', $department->id)->select('id'))
                ->exists()) {
                return null;
            }

            return OutboundEmail::query()->create([
                'ticket_id' => $ticket->id,
                'message_id' => OutboundEmail::newMessageId(
                    $department->mail_from_address ?: (string) config('mail.from.address')
                ),
                'to_address' => $email,
                'kind' => OutboundEmail::KIND_CONFIRMATION,
            ]);
        });
    }
}
