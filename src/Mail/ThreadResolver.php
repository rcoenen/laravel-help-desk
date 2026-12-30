<?php

namespace JeffersonGoncalves\HelpDesk\Mail;

use JeffersonGoncalves\HelpDesk\Models\OutboundEmail;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketComment;

class ThreadResolver
{
    public function resolve(array $parsedEmail): ?Ticket
    {
        // 1. Try matching via In-Reply-To header
        if (! empty($parsedEmail['in_reply_to'])) {
            $ticket = $this->findByEmailMessageId($parsedEmail['in_reply_to'], $parsedEmail['from_address'] ?? null);
            if ($ticket && $this->maySenderJoin($ticket, $parsedEmail)) {
                return $ticket;
            }
        }

        // 2. Try matching via References header
        if (! empty($parsedEmail['references'])) {
            $references = is_string($parsedEmail['references'])
                ? preg_split('/\s+/', $parsedEmail['references'])
                : $parsedEmail['references'];

            foreach (array_reverse($references) as $reference) {
                $ticket = $this->findByEmailMessageId(trim($reference), $parsedEmail['from_address'] ?? null);
                if ($ticket && $this->maySenderJoin($ticket, $parsedEmail)) {
                    return $ticket;
                }
            }
        }

        // 3. Try matching via subject line reference number
        if (! empty($parsedEmail['subject']) && config('help-desk.email.inbound.match_subject_reference', true)) {
            $ticket = $this->findBySubjectReference($parsedEmail['subject']);
            if ($ticket && $this->maySenderJoin($ticket, $parsedEmail)) {
                return $ticket;
            }
        }

        return null;
    }

    /**
     * Match an answer to a mail we sent to a requester without an account.
     * See ThreadMatch for what exact means and what a ticket without it does.
     *
     * @param  array<string, mixed>  $parsedEmail
     */
    public function resolveAnswer(array $parsedEmail, string $fromAddress): ThreadMatch
    {
        $ids = $this->namedMessageIds($parsedEmail);

        if ($ids === []) {
            return new ThreadMatch;
        }

        $order = array_flip($ids);
        $from = mb_strtolower(trim($fromAddress));

        // A deleted ticket has no relation here, so its mails match nothing.
        $sent = OutboundEmail::query()
            ->with('ticket')
            ->whereIn('message_id', $ids)
            ->get()
            ->filter(fn (OutboundEmail $email): bool => $email->ticket !== null)
            ->sortBy(fn (OutboundEmail $email): int => $order[$email->message_id] ?? PHP_INT_MAX);

        $exact = $sent->first(fn (OutboundEmail $email): bool => $email->to_address === $from);

        return new ThreadMatch(($exact ?? $sent->first())?->ticket, $exact !== null);
    }

    /**
     * The ids in In-Reply-To, then those in References from the latest back.
     *
     * @param  array<string, mixed>  $parsedEmail
     * @return list<string>
     */
    protected function namedMessageIds(array $parsedEmail): array
    {
        $split = fn (mixed $value): array => preg_split(
            '/[\s,<>]+/', is_array($value) ? implode(' ', $value) : (string) $value, -1, PREG_SPLIT_NO_EMPTY
        ) ?: [];

        $ids = array_merge(
            $split($parsedEmail['in_reply_to'] ?? null),
            array_reverse($split($parsedEmail['references'] ?? null)),
        );

        return array_map(
            fn (string $id): string => "<{$id}>",
            array_slice(array_values(array_unique($ids)), 0, 100),
        );
    }

    /**
     * Anyone who has seen a mail of a guest ticket knows its ids, so there the
     * sender also has to be the requester. Tickets with an account are checked
     * by whoever resolves the user.
     *
     * @param  array<string, mixed>  $parsedEmail
     */
    protected function maySenderJoin(Ticket $ticket, array $parsedEmail): bool
    {
        return ! $ticket->isFromGuest()
            || $ticket->isFromGuestWithEmail($parsedEmail['from_address'] ?? null);
    }

    protected function findByEmailMessageId(string $messageId, ?string $from): ?Ticket
    {
        // Check tickets
        $ticket = Ticket::where('email_message_id', $messageId)->first();
        if ($ticket) {
            return $ticket;
        }

        // Check comments
        $comment = TicketComment::where('email_message_id', $messageId)->first();
        if ($comment) {
            return $comment->ticket;
        }

        // The Message-ID of a notification: the ticket's uuid and a suffix.
        // Only for the requester: staff get notifications too, and their
        // out-of-office would become a reply that the requester sees.
        if (preg_match('/^<?([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})-/i', trim($messageId), $matches)) {
            $ticket = Ticket::where('uuid', strtolower($matches[1]))->first();
            $requester = $ticket?->requesterEmail();

            return filled($requester) && mb_strtolower(trim((string) $from)) === mb_strtolower($requester) ? $ticket : null;
        }

        return null;
    }

    protected function findBySubjectReference(string $subject): ?Ticket
    {
        $prefix = preg_quote(config('help-desk.ticket.reference_prefix', 'HD'), '/');

        if (preg_match('/'.$prefix.'-(\d+)/', $subject, $matches)) {
            $referenceNumber = $prefix.'-'.$matches[1];

            return Ticket::where('reference_number', $referenceNumber)->first();
        }

        return null;
    }
}
