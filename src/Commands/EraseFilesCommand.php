<?php

namespace JeffersonGoncalves\HelpDesk\Commands;

use Illuminate\Console\Command;
use JeffersonGoncalves\HelpDesk\Services\FileEraser;

class EraseFilesCommand extends Command
{
    protected $signature = 'help-desk:erase-files
                            {--batch= : Only the files of this batch}';

    protected $description = 'Erase the stored files that are still listed for erasure';

    public function __construct(
        protected FileEraser $fileEraser,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $left = $this->fileEraser->work($this->option('batch') ?: null);

        if ($left > 0) {
            $this->error("{$left} file(s) or folder(s) could not be erased and stay listed.");

            return self::FAILURE;
        }

        $this->info('Every listed file is erased.');

        return self::SUCCESS;
    }
}
