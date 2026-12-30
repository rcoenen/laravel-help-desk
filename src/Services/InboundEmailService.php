<?php

namespace JeffersonGoncalves\HelpDesk\Services;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use JeffersonGoncalves\HelpDesk\Events\InboundEmailReceived;
use JeffersonGoncalves\HelpDesk\Events\InboundEmailRecovered;
use JeffersonGoncalves\HelpDesk\Jobs\FetchInboundEmail;
use JeffersonGoncalves\HelpDesk\Mail\AddressList;
use JeffersonGoncalves\HelpDesk\Mail\ChannelResolver;
use JeffersonGoncalves\HelpDesk\Mail\Drivers\ResendDriver;
use JeffersonGoncalves\HelpDesk\Mail\EmailParser;
use JeffersonGoncalves\HelpDesk\Models\InboundEmail;
use JeffersonGoncalves\HelpDesk\Models\InboundMail;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use Throwable;

class InboundEmailService
{
    public function __construct(
        protected EmailParser $emailParser,
        protected ChannelResolver $channelResolver,
        protected AttachmentService $attachmentService,
        protected ResendDriver $resendDriver,
    ) {}

    /**
     * Store an email that came with its content.
     */
    public function store(array $data): InboundEmail
    {
        $existing = InboundEmail::where('message_id', $data['message_id'])->first();

        if ($existing) {
            return $existing;
        }

        // Not a column: kept as the header it is, which decides what we send.
        if (filled($autoSubmitted = Arr::pull($data, 'auto_submitted'))) {
            $data['headers'] ??= ['auto-submitted' => $autoSubmitted];
        }

        $inboundEmail = InboundEmail::createOrFirst(
            ['provider_id' => $data['provider_id'] ?? $this->idFromMessageId($data['message_id'])],
            $data + [
                'received_at' => now(),
                'next_attempt_at' => $this->nextAttemptAt(0),
            ],
        );

        if ($inboundEmail->wasRecentlyCreated) {
            event(new InboundEmailReceived($inboundEmail));
        }

        return $inboundEmail;
    }

    /**
     * Store that an email arrived, before anything is fetched, and queue the
     * fetching. The same provider id twice gives the same row.
     *
     * @param  array<string, mixed>  $parsed  as the driver's parseWebhookPayload() returns it
     */
    public function recordArrival(string $provider, array $parsed, bool $recovered = false): InboundEmail
    {
        $parsed = $this->withoutNullBytes($parsed);
        $providerId = (string) $parsed['email_id'];

        $existing = InboundEmail::where('provider_id', $providerId)->first()
            ?? $this->adoptEarlierRow($provider, $providerId, $parsed);

        if ($existing) {
            return $existing;
        }

        // Read without a Message-ID the parser makes one up, which would hide
        // that there is none.
        $messageId = $parsed['message_id'] ?? null;
        $parsedEmail = $this->emailParser->parse($parsed);

        $inboundEmail = new InboundEmail([
            'to_addresses' => $parsedEmail['to_addresses'],
            'cc_addresses' => $parsedEmail['cc_addresses'],
            'received_for' => $parsed['received_for'] ?? [],
        ]);

        $inboundEmail = InboundEmail::createOrFirst(['provider_id' => $providerId], [
            ...$inboundEmail->only(['to_addresses', 'cc_addresses', 'received_for']),
            'provider' => $provider,
            'email_channel_id' => $this->channelResolver->resolve($inboundEmail->namedAddresses(), $provider)?->id,
            'message_id' => $this->fit($messageId),
            'from_address' => $this->fit($parsedEmail['from_address']),
            'from_name' => $this->fit($parsedEmail['from_name']),
            'subject' => $this->fit($parsedEmail['subject']),
            'raw_payload' => config('help-desk.email.inbound.store_raw_payload') ? json_encode($parsed['raw_payload'] ?? null) : null,
            'expected_attachments' => count($parsed['attachments_metadata'] ?? []),
            'status' => 'pending',
            'received_at' => $this->receivedAt($parsed) ?? now(),
            'recovered_at' => $recovered ? now() : null,
            'next_attempt_at' => $this->nextAttemptAt(0),
        ]);

        if ($inboundEmail->wasRecentlyCreated) {
            FetchInboundEmail::dispatch($inboundEmail->id);

            if ($recovered) {
                event(new InboundEmailRecovered($inboundEmail));
            }
        }

        return $inboundEmail;
    }

    public function markProcessed(InboundEmail $inboundEmail, ?int $ticketId = null, ?int $commentId = null): void
    {
        $inboundEmail->markProcessed($ticketId, $commentId);
    }

    public function markFailed(InboundEmail $inboundEmail, string $errorMessage): void
    {
        $inboundEmail->markFailed($errorMessage);
    }

    public function markIgnored(InboundEmail $inboundEmail): void
    {
        $inboundEmail->markIgnored();
    }

    /**
     * How many mails were held over the daily limit and wait for a release.
     * List them with InboundEmail::held().
     */
    public function heldCount(): int
    {
        return InboundEmail::held()->count();
    }

    /**
     * Open a mail that was held over the daily limit as a ticket after all.
     * False when it was not held, for example because a colleague was first.
     */
    public function release(InboundEmail $inboundEmail): bool
    {
        $released = InboundEmail::whereKey($inboundEmail->id)
            ->where('status', 'held')
            ->update(['status' => 'pending', 'error_message' => null, 'released_at' => now()]);

        $inboundEmail->refresh();

        if ($released > 0) {
            event(new InboundEmailReceived($inboundEmail));
        }

        return $released > 0;
    }

    /**
     * Put a failed email, or a step that was given up on, back in line: the
     * next check tries it as if it were new, however old it is. False when
     * there is nothing to try, for example because a colleague was first.
     */
    public function retry(InboundEmail $inboundEmail): bool
    {
        $again = ['gave_up_at' => null, 'attempts' => 0, 'next_attempt_at' => now()];

        $updated = InboundEmail::whereKey($inboundEmail->id)
            ->where(fn (Builder $query) => $query
                ->where('status', 'failed')
                // Never planned, so no check picks it up by itself any more.
                ->orWhere(fn (Builder $query) => $query->where('status', 'pending')->whereNull('next_attempt_at')))
            ->update(['status' => 'pending'] + $again)
            ?: InboundEmail::whereKey($inboundEmail->id)->processed()->whereNotNull('follow_up')->whereNotNull('gave_up_at')->update($again);

        $inboundEmail->refresh();

        return $updated > 0;
    }

    /**
     * Take an email off the list of unfinished ones: someone dealt with it in
     * another way. It is not tried again and goes at the end of the retention.
     * One that is planned for another try is left alone: it may be under way.
     */
    public function dismiss(InboundEmail $inboundEmail): bool
    {
        $updated = InboundEmail::whereKey($inboundEmail->id)
            ->where(fn (Builder $query) => $query
                ->whereIn('status', ['held', 'locked', 'failed'])
                ->orWhere(fn (Builder $query) => $query
                    ->where('status', 'pending')->whereNull('next_attempt_at')->where('created_at', '<', now()->subHour())))
            ->update(['status' => 'ignored', 'processed_at' => now()])
            ?: InboundEmail::whereKey($inboundEmail->id)->processed()->whereNotNull('gave_up_at')->update(['follow_up' => null]);

        $inboundEmail->refresh();

        return $updated > 0;
    }

    /**
     * When to try again after so many retries: the pause doubles, up to a day.
     */
    public function nextAttemptAt(int $attempts): Carbon
    {
        $first = (int) config('help-desk.email.inbound.recovery.first_pause_minutes', 10);

        return now()->addMinutes((int) min(1440, $first * 2 ** min($attempts, 20)));
    }

    /**
     * Empty a row down to the provider's id and the hashes of the email and of
     * where it arrived, so the check knows it was here and does not bring it back. Files that belong to
     * a ticket are left to whoever erases the ticket. With $onlyWhen a row whose status has changed in
     * the meantime is left alone.
     */
    public function erase(InboundEmail $inboundEmail, ?string $onlyWhen = null): void
    {
        $inboundEmail->getConnection()->transaction(function () use ($inboundEmail, $onlyWhen): void {
            $row = InboundEmail::query()->lockForUpdate()->find($inboundEmail->id);

            if (! $row || $row->isErased() || ($onlyWhen !== null && $row->status !== $onlyWhen)) {
                return;
            }

            $this->attachmentService->deleteUnusedInbound($row);

            $keep = ['id', 'provider', 'provider_id', 'mail_key', 'inbound_mail_id', 'status', 'attempts', 'created_at', 'updated_at'];
            $empty = array_fill_keys(array_diff($row->getFillable(), $keep), null);

            $row->forceFill([
                ...$empty,
                'arrived_at_hash' => $row->arrivedAtHash(),
                'provider_id' => $row->provider_id ?? ($row->message_id !== null ? $this->idFromMessageId($row->message_id) : null),
                'status' => 'erased',
                'erased_at' => now(),
            ])->save();

            $mail = InboundMail::query()->lockForUpdate()->find($row->inbound_mail_id);

            if ($mail && ! $mail->arrivals()->whereNull('erased_at')->exists()) {
                $mail->update([
                    'email_channel_id' => null,
                    'ticket_id' => null,
                    'comment_id' => null,
                    'opened_ticket' => false,
                    'received_at' => null,
                    'processed_at' => null,
                    'erased_at' => now(),
                ]);
            }
        });

        $inboundEmail->refresh();
    }

    /**
     * Erase every email that opened this ticket or was a reply on it. Call it
     * before the ticket row goes: the link to the emails goes with it.
     */
    public function eraseForTicket(Ticket|int $ticket): int
    {
        $rows = InboundEmail::where('ticket_id', $ticket instanceof Ticket ? $ticket->id : $ticket)->get();
        $rows->each(fn (InboundEmail $row) => $this->erase($row));

        return $rows->count();
    }

    public function cleanOldEmails(?int $days = null): int
    {
        $days = $days ?? config('help-desk.email.inbound.retention_days', 30);
        $before = now()->subDays($days);

        // While the provider still lists an email its row has to stay, empty,
        // or the check would bring the email back.
        $listed = now()->subDays((int) config('help-desk.email.inbound.recovery.lookback_days', 29) + 1);
        $count = 0;

        // Not a held email: it is on no ticket and waits for someone. Not while
        // something still has to happen after processing either. What was given
        // up on is kept as long, counted from that moment. Without a provider
        // it came with its content.
        $done = fn (array $statuses): Closure => fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query
                ->whereIn('status', $statuses)
                ->where(fn (Builder $query) => $query->whereNull('follow_up')->orWhere('gave_up_at', '<', $before)))
            ->orWhere(fn (Builder $query) => $query
                ->where('status', 'failed')
                ->where(fn (Builder $query) => $query->whereNotNull('fetched_at')->orWhereNull('provider'))
                ->where('gave_up_at', '<', $before));

        InboundEmail::where('created_at', '<', $before)
            ->where('created_at', '>=', $listed)
            ->whereNotNull('provider')
            ->where($done(['processed', 'ignored']))
            ->eachById(function (InboundEmail $row) use (&$count): void {
                $this->erase($row, $row->status);
                $count += (int) $row->isErased();
            });

        InboundEmail::where('created_at', '<', $before)
            ->where(fn ($query) => $query->whereNull('provider')->orWhere('created_at', '<', $listed))
            ->where($done(['processed', 'ignored', 'erased']))
            ->eachById(function (InboundEmail $row) use (&$count): void {
                $count += (int) $this->deleteWithFiles($row);
            });

        // What was stored before the provider was given up on. The row stays,
        // to be seen.
        InboundEmail::where('gave_up_at', '<', $before)
            ->where('status', 'failed')
            ->whereNull('fetched_at')
            ->eachById(fn (InboundEmail $row) => $this->attachmentService->deleteUnusedInbound($row));

        InboundMail::where('created_at', '<', min($before, $listed))->whereDoesntHave('arrivals')->delete();

        return $count;
    }

    protected function deleteWithFiles(InboundEmail $inboundEmail): bool
    {
        return $inboundEmail->getConnection()->transaction(function () use ($inboundEmail): bool {
            $row = InboundEmail::query()->lockForUpdate()->find($inboundEmail->id);

            // It can be tried again or released in the meantime.
            if (! $row || $row->status !== $inboundEmail->status) {
                return false;
            }

            if (! $row->isErased()) {
                $this->attachmentService->deleteUnusedInbound($row);
            }

            return (bool) $row->delete();
        });
    }

    /** @param  array<string, mixed>  $parsed */
    protected function receivedAt(array $parsed): ?Carbon
    {
        return isset($parsed['received_at'])
            ? Carbon::parse($parsed['received_at'])->setTimezone(config('app.timezone'))
            : null;
    }

    /**
     * Cut a value to the length of a string column.
     */
    public function fit(?string $value): ?string
    {
        return $value === null ? null : mb_substr($value, 0, 255);
    }

    /**
     * PostgreSQL refuses a null byte in text, which would keep an email out for
     * good.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public function withoutNullBytes(array $data): array
    {
        return Arr::map($data, fn ($value) => match (true) {
            is_array($value) => $this->withoutNullBytes($value),
            is_string($value) => str_replace("\0", '', $value),
            default => $value,
        });
    }

    protected function idFromMessageId(string $messageId): string
    {
        return 'message-id:'.hash('sha256', $messageId);
    }

    /**
     * A row from before provider ids were kept already is this email, when that
     * can be established. A Message-ID alone does not: the sender chooses it.
     *
     * @param  array<string, mixed>  $parsed
     */
    protected function adoptEarlierRow(string $provider, string $providerId, array $parsed): ?InboundEmail
    {
        if (blank($parsed['message_id'] ?? null)) {
            return null;
        }

        $row = InboundEmail::where('message_id', $this->fit($parsed['message_id']))
            ->whereNull('provider')
            ->where(fn ($query) => $query->whereNull('provider_id')->orWhere('provider_id', 'like', 'message-id:%'))
            ->get()
            ->first(fn (InboundEmail $row): bool => $this->isSameArrival($row, $provider, $providerId, $parsed));

        $row?->update(['provider' => $provider, 'provider_id' => $providerId, 'fetched_at' => $row->created_at]);

        return $row;
    }

    /**
     * By the provider's id in the payload when that was kept. Otherwise the
     * sender, the subject, the addressees and the text have to be equal, and the
     * row has to be written when the provider received the email, not before.
     *
     * @param  array<string, mixed>  $parsed
     */
    protected function isSameArrival(InboundEmail $row, string $provider, string $providerId, array $parsed): bool
    {
        $payload = json_decode((string) $row->raw_payload, true);
        $knownId = $payload['data']['email_id'] ?? $payload['email_id'] ?? null;

        if ($knownId !== null) {
            return $knownId === $providerId;
        }

        $receivedAt = $this->receivedAt($parsed);
        $email = $this->emailParser->parse($parsed);

        return $receivedAt !== null
            && $row->created_at !== null
            && $row->created_at->betweenIncluded($receivedAt->copy()->subMinutes(5), $receivedAt->copy()->addDay())
            && mb_strtolower((string) $row->from_address) === mb_strtolower((string) $this->fit($email['from_address']))
            && (string) $row->subject === (string) $this->fit($email['subject'])
            && AddressList::parse($row->to_addresses) === AddressList::parse($email['to_addresses'])
            && $this->hasSameText($row, $provider, $providerId);
    }

    /**
     * An arrival comes without its text, so that is fetched. When that fails the
     * email counts as another one: a second ticket is better than a lost email.
     */
    protected function hasSameText(InboundEmail $row, string $provider, string $providerId): bool
    {
        if ($provider !== $this->resendDriver->getDriverName()) {
            return false;
        }

        try {
            $content = $this->withoutNullBytes($this->resendDriver->fetchEmailContent(
                $providerId,
                (string) config('help-desk.email.inbound.resend.api_key'),
            ));
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        return (string) $row->text_body === (string) $content['text_body']
            && (string) $row->html_body === (string) $content['html_body'];
    }
}
