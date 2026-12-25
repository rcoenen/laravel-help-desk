<?php

namespace JeffersonGoncalves\HelpDesk\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Files written inside a transaction that is still open. A file does not roll
 * back, so when the transaction does, also an enclosing one, it is deleted.
 *
 * It follows the transaction events: a rollback callback on the connection
 * does not exist in every supported Laravel, and is lost once the nested
 * transaction it was registered in has committed.
 */
class UncommittedFiles
{
    /** @var list<array{connection: string, level: int, disk: string, path: string}> */
    protected array $files = [];

    public function __construct(
        protected FileEraser $eraser,
    ) {}

    /** Call it inside the transaction, once the file is written. */
    public function track(Connection $connection, string $disk, string $path): void
    {
        if ($connection->transactionLevel() > 0) {
            $this->files[] = [
                'connection' => (string) $connection->getName(),
                'level' => $connection->transactionLevel(),
                'disk' => $disk,
                'path' => $path,
            ];
        }
    }

    /**
     * What is left from before was committed: its event is not fired when a
     * callback after the commit throws.
     */
    public function began(TransactionBeginning $event): void
    {
        if ($event->connection->transactionLevel() === 1) {
            $this->take($event->connectionName, 0);
        }
    }

    /** A nested transaction hands its files to the one around it. */
    public function committed(TransactionCommitted $event): void
    {
        $level = $event->connection->transactionLevel();

        foreach ($this->take($event->connectionName, $level) as $file) {
            if ($level > 0) {
                $this->files[] = ['level' => $level] + $file;
            }
        }
    }

    public function rolledBack(TransactionRolledBack $event): void
    {
        $level = $event->connection->transactionLevel();

        foreach ($this->take($event->connectionName, $level) as $file) {
            $left = 1;

            // Nothing may be thrown here: it would hide why it rolled back.
            try {
                $left = $this->eraser->work($this->eraser->schedule([$file], 'Rolled back'));
            } catch (Throwable $e) {
                report($e);
                rescue(fn () => Storage::disk($file['disk'])->delete($file['path']));
            }

            // Its place on the list rolls back too when the transaction around
            // this one does, so that one has to list it again.
            if ($left > 0 && $level > 0) {
                $this->files[] = ['level' => $level] + $file;
            }
        }
    }

    /**
     * Forget and return the files of the transactions above a level.
     *
     * @return list<array{connection: string, level: int, disk: string, path: string}>
     */
    protected function take(string $connection, int $level): array
    {
        [$taken, $kept] = collect($this->files)
            ->partition(fn (array $file): bool => $file['connection'] === $connection && $file['level'] > $level);

        $this->files = array_values($kept->all());

        return array_values($taken->all());
    }
}
