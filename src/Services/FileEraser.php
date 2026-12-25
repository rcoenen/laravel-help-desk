<?php

namespace JeffersonGoncalves\HelpDesk\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JeffersonGoncalves\HelpDesk\Models\PendingFileDeletion;
use League\Flysystem\WhitespacePathNormalizer;
use RuntimeException;
use Throwable;

/**
 * Erases stored files from a saved list.
 *
 * A file does not come back when the transaction around it rolls back or when
 * the next file fails, so files are never erased together with their records.
 * They are listed in the same transaction, and worked off after it.
 */
class FileEraser
{
    /**
     * List files to erase. Nothing is erased yet: call work() with the returned
     * batch once your transaction has committed, or leave it to the
     * help-desk:erase-files command.
     *
     * The list lives on the help desk connection, so a transaction only covers
     * it when it runs on that connection.
     *
     * @param  array<int, array{disk: string, path: string, is_directory?: bool}>  $files
     * @param  string|null  $context  Free text that tells people what the files belonged to.
     */
    public function schedule(array $files, ?string $context = null): string
    {
        $batch = (string) Str::uuid();
        $now = now();

        $rows = array_map(fn (array $file): array => [
            'batch' => $batch,
            'disk' => $file['disk'],
            'path' => $this->normalizePath($file['path']),
            'is_directory' => $file['is_directory'] ?? false,
            'context' => $context,
            'created_at' => $now,
            'updated_at' => $now,
        ], array_values($files));

        (new PendingFileDeletion)->getConnection()->transaction(function () use ($rows): void {
            foreach (array_chunk($rows, 500) as $chunk) {
                PendingFileDeletion::query()->insert($chunk);
            }
        });

        return $batch;
    }

    /**
     * Erase what is listed, of one batch or of all, and return how many are
     * left. A failure is recorded on its row and never stops the others.
     */
    public function work(?string $batch = null): int
    {
        $listed = fn (): Builder => PendingFileDeletion::query()
            ->when($batch !== null, fn (Builder $query) => $query->where('batch', $batch));

        foreach ($listed()->orderBy('is_directory')->orderBy('id')->get() as $pending) {
            // Erasing the folder would take along a file that just failed and is
            // still listed, so the folder waits for the files of its batch.
            if ($pending->is_directory && $this->hasFilesLeft($pending->batch)) {
                continue;
            }

            try {
                $this->erase($pending);
            } catch (Throwable $e) {
                $pending->update([
                    'attempts' => $pending->attempts + 1,
                    'last_error' => Str::limit($e->getMessage(), 1000),
                ]);

                continue;
            }

            $pending->delete();
        }

        return $listed()->count();
    }

    protected function hasFilesLeft(string $batch): bool
    {
        return PendingFileDeletion::query()
            ->where('batch', $batch)
            ->where('is_directory', false)
            ->exists();
    }

    protected function erase(PendingFileDeletion $pending): void
    {
        $disk = Storage::disk($pending->disk);
        $failure = null;

        try {
            $erased = $pending->is_directory
                ? $disk->deleteDirectory($pending->path)
                : $disk->delete($pending->path);
        } catch (Throwable $e) {
            $erased = false;
            $failure = $e;
        }

        // Not every disk accepts deleting what is already gone.
        if (! $erased && $disk->exists($pending->path)) {
            throw $failure ?? new RuntimeException("The disk [{$pending->disk}] did not delete the path.");
        }
    }

    /**
     * Refuses a path that comes down to the root: as a folder it would erase
     * the whole disk.
     */
    protected function normalizePath(string $path): string
    {
        $normalized = (new WhitespacePathNormalizer)->normalizePath($path);

        if ($normalized === '') {
            throw new InvalidArgumentException('The root of a disk cannot be erased.');
        }

        return $normalized;
    }
}
