<?php

namespace JeffersonGoncalves\HelpDesk\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\LazyCollection;
use JeffersonGoncalves\HelpDesk\Events\InboundEmailFailed;
use JeffersonGoncalves\HelpDesk\Events\InboundEmailReceived;
use JeffersonGoncalves\HelpDesk\Jobs\FetchInboundEmail;
use JeffersonGoncalves\HelpDesk\Mail\Drivers\ResendDriver;
use JeffersonGoncalves\HelpDesk\Models\EmailChannel;
use JeffersonGoncalves\HelpDesk\Models\InboundEmail;

class InboundRecoveryService
{
    protected const LAST_COMPLETED = 'help-desk:inbound-recovery:last-completed';

    public function __construct(
        protected ResendDriver $resendDriver,
        protected InboundEmailService $inboundEmailService,
    ) {}

    /**
     * Bring in the emails the provider has and this database does not.
     *
     * @return int how many were missing
     */
    public function recoverMissing(): int
    {
        if (! $this->usesResend()) {
            return 0;
        }

        $since = $this->lookbackStart();
        $until = $this->graceEnd();
        $apiKey = (string) config('help-desk.email.inbound.resend.api_key');
        $missing = 0;

        LazyCollection::make(fn () => $this->resendDriver->listReceived($apiKey, $since))
            ->filter(fn (array $parsed): bool => filled($parsed['email_id'])
                && Carbon::parse($parsed['received_at'] ?? $since)->betweenIncluded($since, $until))
            ->chunk(100)
            ->each(function (LazyCollection $parsedEmails) use (&$missing): void {
                $parsedEmails = $parsedEmails->collect();
                $known = InboundEmail::whereIn('provider_id', $parsedEmails->pluck('email_id'))->pluck('provider_id')->flip();

                foreach ($parsedEmails as $parsed) {
                    if (! $known->has($parsed['email_id'])
                        && $this->inboundEmailService->recordArrival('resend', $parsed, recovered: true)->wasRecentlyCreated) {
                        $missing++;
                    }
                }
            });

        return $missing;
    }

    /**
     * Try again what is pending, failed or locked and due, the highest channel
     * first, and give up on what was tried often enough.
     *
     * @return int how many were tried again
     */
    public function retryWaiting(): int
    {
        $this->giveUpOnOldOnes();

        $rows = $this->waiting()
            ->where(fn (Builder $query) => $query
                ->where('status', 'locked')
                ->orWhere('next_attempt_at', '<=', now())
                ->orWhere(fn (Builder $query) => $query
                    ->whereNull('next_attempt_at')
                    ->whereBetween('created_at', [$this->lookbackStart(), $this->graceEnd()])))
            ->with('emailChannel')
            ->get(['id', 'email_channel_id', 'provider', 'status', 'attempts', 'fetched_at', 'received_at'])
            ->sortBy([
                fn (InboundEmail $a, InboundEmail $b): int => ($b->emailChannel->priority ?? PHP_INT_MIN) <=> ($a->emailChannel->priority ?? PHP_INT_MIN),
                fn (InboundEmail $a, InboundEmail $b): int => $a->id <=> $b->id,
            ]);

        return $rows->filter(fn (InboundEmail $row): bool => $this->retry($row))->count();
    }

    public function markCompleted(): void
    {
        Cache::forever(self::LAST_COMPLETED, now()->toIso8601String());
    }

    /**
     * When the check last ran to its end, or null when it never did. Compare it
     * with your schedule to notice that the check itself has stopped.
     */
    public function lastCompletedAt(): ?Carbon
    {
        $moment = Cache::get(self::LAST_COMPLETED);

        return is_string($moment) ? Carbon::parse($moment)->setTimezone(config('app.timezone')) : null;
    }

    protected function retry(InboundEmail $row): bool
    {
        // Being over quota can last for weeks and says nothing about the email.
        if ($row->status !== 'locked') {
            if ($row->attempts >= (int) config('help-desk.email.inbound.recovery.max_attempts', 24)) {
                $this->giveUp($row);

                return false;
            }

            // On the old values, so two checks at once do not both retry it.
            $claimed = $this->waiting()
                ->whereKey($row->id)
                ->where('attempts', $row->attempts)
                ->update([
                    'status' => 'pending',
                    'attempts' => $row->attempts + 1,
                    'next_attempt_at' => $this->inboundEmailService->nextAttemptAt($row->attempts + 1),
                ]);

            if ($claimed === 0) {
                return false;
            }
        }

        if ($row->awaitsContent()) {
            FetchInboundEmail::dispatch($row->id);
        } elseif ($fresh = $row->fresh()) {
            event(new InboundEmailReceived($fresh));
        }

        return true;
    }

    protected function giveUpOnOldOnes(): void
    {
        $this->waiting()
            ->whereNotNull('next_attempt_at')
            ->where('received_at', '<', $this->lookbackStart())
            ->get()
            ->each(fn (InboundEmail $row) => $this->giveUp($row));
    }

    protected function giveUp(InboundEmail $row): void
    {
        $given = $this->waiting()->whereKey($row->id)->update(['status' => 'failed', 'gave_up_at' => now()]);

        if ($given > 0 && $fresh = $row->fresh()) {
            event(new InboundEmailFailed($fresh));
        }
    }

    /** @return Builder<InboundEmail> */
    protected function waiting(): Builder
    {
        return InboundEmail::query()
            ->whereIn('status', ['pending', 'failed', 'locked'])
            ->whereNull('gave_up_at');
    }

    protected function usesResend(): bool
    {
        return config('help-desk.email.inbound.driver') === 'resend'
            || EmailChannel::byDriver('resend')->exists();
    }

    protected function lookbackStart(): Carbon
    {
        return now()->subDays((int) config('help-desk.email.inbound.recovery.lookback_days', 29));
    }

    protected function graceEnd(): Carbon
    {
        return now()->subMinutes((int) config('help-desk.email.inbound.recovery.grace_minutes', 60));
    }
}
