<?php

namespace JeffersonGoncalves\HelpDesk\Commands;

use Illuminate\Console\Command;
use JeffersonGoncalves\HelpDesk\Services\InboundRecoveryService;
use Throwable;

class RecoverInboundCommand extends Command
{
    protected $signature = 'help-desk:recover-inbound';

    protected $description = 'Bring in emails the webhook missed and retry the ones that were not processed';

    public function handle(InboundRecoveryService $recovery): int
    {
        $error = null;
        $missing = 0;

        // A provider that does not answer is no reason to leave the emails
        // that are already here.
        try {
            $missing = $recovery->recoverMissing();
        } catch (Throwable $e) {
            $error = $e;
        }

        $retried = $recovery->retryWaiting();

        $this->info("Brought in {$missing} missing email(s), retried {$retried}.");

        if ($error !== null) {
            report($error);
            $this->error("The list of received emails is incomplete: {$error->getMessage()}");

            return self::FAILURE;
        }

        $recovery->markCompleted();

        return self::SUCCESS;
    }
}
