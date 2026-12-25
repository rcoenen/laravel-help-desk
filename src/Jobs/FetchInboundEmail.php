<?php

namespace JeffersonGoncalves\HelpDesk\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use JeffersonGoncalves\HelpDesk\Models\InboundEmail;
use JeffersonGoncalves\HelpDesk\Services\InboundEmailFetcher;

class FetchInboundEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // A failure is kept on the row, and help-desk:recover-inbound retries it.
    public int $tries = 1;

    public function __construct(
        public readonly int $inboundEmailId,
    ) {}

    public function handle(InboundEmailFetcher $fetcher): void
    {
        $inboundEmail = InboundEmail::find($this->inboundEmailId);

        if ($inboundEmail) {
            $fetcher->fetch($inboundEmail);
        }
    }
}
