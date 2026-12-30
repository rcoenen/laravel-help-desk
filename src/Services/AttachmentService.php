<?php

namespace JeffersonGoncalves\HelpDesk\Services;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use JeffersonGoncalves\HelpDesk\Contracts\AttachmentRepository;
use JeffersonGoncalves\HelpDesk\Events\AttachmentAdded;
use JeffersonGoncalves\HelpDesk\Events\AttachmentRemoved;
use JeffersonGoncalves\HelpDesk\Exceptions\TicketNotFoundException;
use JeffersonGoncalves\HelpDesk\Models\InboundEmail;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketAttachment;
use JeffersonGoncalves\HelpDesk\Models\TicketComment;
use JeffersonGoncalves\HelpDesk\Support\StoredFiles;
use RuntimeException;

class AttachmentService implements AttachmentRepository
{
    public function __construct(
        protected FileEraser $files,
        protected UncommittedFiles $uncommitted,
    ) {}

    public function store(Ticket $ticket, UploadedFile $file, Model $uploadedBy, ?TicketComment $comment = null): TicketAttachment
    {
        $disk = config('help-desk.ticket.attachment_disk', 'local');
        $path = config('help-desk.ticket.attachment_path', 'help-desk/attachments');

        $attributes = [
            'comment_id' => $comment?->id,
            'uploaded_by_type' => $uploadedBy->getMorphClass(),
            'uploaded_by_id' => $uploadedBy->getKey(),
            'file_name' => $file->getClientOriginalName(),
            'disk' => $disk,
            'mime_type' => $file->getMimeType(),
            'file_size' => $file->getSize(),
            'metadata' => ['uploader' => TicketAttachment::snapshotOf($uploadedBy)],
        ];

        return $this->record($ticket, $attributes, fn () => $file->store($path.'/'.$ticket->uuid, $disk));
    }

    public function storeFromPath(Ticket $ticket, string $filePath, string $fileName, string $mimeType, int $fileSize, Model $uploadedBy, ?TicketComment $comment = null): TicketAttachment
    {
        $disk = config('help-desk.ticket.attachment_disk', 'local');
        $storagePath = config('help-desk.ticket.attachment_path', 'help-desk/attachments');

        // A generated name, as in store(): the source's basename can repeat
        // (tempnam() on Windows has ~65k names), overwriting an earlier file.
        $extension = pathinfo($filePath, PATHINFO_EXTENSION);
        $destination = $storagePath.'/'.$ticket->uuid.'/'.Str::random(40).($extension === '' ? '' : '.'.$extension);
        $attributes = [
            'comment_id' => $comment?->id,
            'uploaded_by_type' => $uploadedBy->getMorphClass(),
            'uploaded_by_id' => $uploadedBy->getKey(),
            'file_name' => $fileName,
            'disk' => $disk,
            'mime_type' => $mimeType,
            'file_size' => $fileSize,
            'metadata' => ['uploader' => TicketAttachment::snapshotOf($uploadedBy)],
        ];

        return $this->record($ticket, $attributes, function () use ($disk, $destination, $filePath) {
            return Storage::disk($disk)->put($destination, file_get_contents($filePath)) ? $destination : false;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  Closure(): (string|false)  $store  Stores the file and returns its path.
     */
    protected function record(Ticket $ticket, array $attributes, Closure $store): TicketAttachment
    {
        // The file is stored inside the transaction, so that one that cannot
        // begin leaves nothing behind.
        return $ticket->runInTransaction(function () use ($ticket, $attributes, $store) {
            // Locked before the file is written, so that a ticket being erased
            // does not leave the file behind.
            $ticket->lockedCopy();

            $path = $store();

            if ($path === false) {
                throw new RuntimeException("Could not store the attachment [{$attributes['file_name']}] on disk [{$attributes['disk']}].");
            }

            // The first cleans up after this transaction, also when its commit
            // fails; the second after one the application has around it.
            StoredFiles::add($attributes['disk'], $path);
            $this->uncommitted->track($ticket->getConnection(), $attributes['disk'], $path);

            $attributes['file_path'] = $path;

            $attachment = $ticket->attachments()->create($attributes);

            event(new AttachmentAdded($ticket, $attachment));

            return $attachment;
        });
    }

    /**
     * Keep a file of an email that has no ticket yet. The place follows from
     * the email and the position, so fetching it again overwrites it.
     *
     * @return array{disk: string, path: string}
     */
    public function putInbound(InboundEmail $inboundEmail, int $index, string $sourcePath, string $extension): array
    {
        $disk = config('help-desk.ticket.attachment_disk', 'local');
        $name = $index.'.'.$extension;
        $path = Storage::disk($disk)->putFileAs($this->inboundDirectory($inboundEmail), new File($sourcePath), $name);

        if ($path === false) {
            throw new RuntimeException("Could not store attachment {$name} on disk {$disk}.");
        }

        return ['disk' => $disk, 'path' => $path];
    }

    /**
     * Put a file that is already in place on a ticket, without copying it.
     */
    public function attachStored(Ticket $ticket, string $disk, string $path, string $fileName, string $mimeType, int $fileSize, ?Model $uploadedBy = null, ?TicketComment $comment = null): TicketAttachment
    {
        $attachment = TicketAttachment::create([
            'ticket_id' => $ticket->id,
            'comment_id' => $comment?->id,
            'uploaded_by_type' => $uploadedBy?->getMorphClass(),
            'uploaded_by_id' => $uploadedBy?->getKey(),
            'file_name' => $fileName,
            'file_path' => $path,
            'disk' => $disk,
            'mime_type' => $mimeType,
            'file_size' => $fileSize,
            'metadata' => $uploadedBy ? ['uploader' => TicketAttachment::snapshotOf($uploadedBy)] : null,
        ]);

        event(new AttachmentAdded($ticket, $attachment));

        return $attachment;
    }

    /**
     * Delete the files kept for an email that no ticket uses, after the commit
     * and by the saved list, so one that fails is tried again.
     */
    public function deleteUnusedInbound(InboundEmail $inboundEmail): void
    {
        $directory = $this->inboundDirectory($inboundEmail);
        $stored = array_values(array_filter(
            $inboundEmail->attachments ?? [],
            fn (array $file): bool => isset($file['disk'], $file['path']),
        ));
        $isUsed = fn (string $path, string $operator = '='): bool => TicketAttachment::where('file_path', $operator, $path)->exists();

        // By directory, because a fetch that failed halfway never got to save
        // which files it had stored.
        $files = $isUsed($directory.'/%', 'like')
            ? array_filter($stored, fn (array $file): bool => ! $isUsed($file['path']))
            : array_map(
                fn (string $disk): array => ['disk' => $disk, 'path' => $directory, 'is_directory' => true],
                $inboundEmail->provider === null && $stored === [] ? [] : array_values(array_unique(
                    [...array_column($stored, 'disk'), config('help-desk.ticket.attachment_disk', 'local')]
                )),
            );

        if ($files === []) {
            return;
        }

        $connection = $inboundEmail->getConnection();

        $connection->transaction(function () use ($connection, $files): void {
            $batch = $this->files->schedule($files, 'Inbound email');

            $connection->afterCommit(fn () => $this->files->work($batch));
        });
    }

    /**
     * The folder of the email an attachment came with, which holds nothing of
     * another ticket. Null when the attachment did not come with an email.
     */
    public function inboundDirectoryOf(TicketAttachment $attachment): ?string
    {
        $directory = dirname((string) $attachment->file_path);

        return preg_match('~/inbound/[0-9a-f]{64}$~', $directory) ? $directory : null;
    }

    protected function inboundDirectory(InboundEmail $inboundEmail): string
    {
        return config('help-desk.ticket.attachment_path', 'help-desk/attachments')
            .'/inbound/'.hash('sha256', (string) ($inboundEmail->provider_id ?? $inboundEmail->id));
    }

    public function contents(TicketAttachment $attachment, string $ticketUuid): string
    {
        // The API checks this server-side before serving the bytes. Here the
        // caller is the only thing between a mismatched pair and a file from
        // another ticket, so it is checked rather than assumed.
        if ($attachment->ticket->uuid !== $ticketUuid) {
            throw TicketNotFoundException::withUuid($ticketUuid);
        }

        return Storage::disk($attachment->disk)->get($attachment->file_path) ?? '';
    }

    public function delete(TicketAttachment $attachment, ?Model $removedBy = null): bool
    {
        Storage::disk($attachment->disk)->delete($attachment->file_path);

        /** @var Ticket $ticket */
        $ticket = $attachment->ticket;

        event(new AttachmentRemoved($ticket, $attachment, $removedBy));

        return $attachment->delete();
    }

    public function isAllowedExtension(string $extension): bool
    {
        $allowed = config('help-desk.ticket.allowed_extensions', []);

        return in_array(strtolower($extension), $allowed);
    }

    public function isWithinSizeLimit(int $sizeInKb): bool
    {
        $maxSize = config('help-desk.ticket.max_file_size', 10240);

        return $sizeInKb <= $maxSize;
    }
}
