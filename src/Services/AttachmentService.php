<?php

namespace JeffersonGoncalves\HelpDesk\Services;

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
use RuntimeException;
use Throwable;

class AttachmentService implements AttachmentRepository
{
    public function store(Ticket $ticket, UploadedFile $file, Model $uploadedBy, ?TicketComment $comment = null): TicketAttachment
    {
        // Locked before the file is written, so that a ticket being erased does
        // not leave the file behind.
        return $ticket->getConnection()->transaction(function () use ($ticket, $file, $uploadedBy, $comment): TicketAttachment {
            $ticket->lockedCopy();

            $disk = config('help-desk.ticket.attachment_disk', 'local');
            $path = config('help-desk.ticket.attachment_path', 'help-desk/attachments');

            $filePath = $file->store($path.'/'.$ticket->uuid, $disk);

            if ($filePath === false) {
                throw new RuntimeException("Could not store the attachment on disk {$disk}.");
            }

            try {
                $attachment = TicketAttachment::create([
                    'ticket_id' => $ticket->id,
                    'comment_id' => $comment?->id,
                    'uploaded_by_type' => $uploadedBy->getMorphClass(),
                    'uploaded_by_id' => $uploadedBy->getKey(),
                    'file_name' => $file->getClientOriginalName(),
                    'file_path' => $filePath,
                    'disk' => $disk,
                    'mime_type' => $file->getMimeType(),
                    'file_size' => $file->getSize(),
                    'metadata' => ['uploader' => TicketAttachment::snapshotOf($uploadedBy)],
                ]);

                event(new AttachmentAdded($ticket, $attachment));
            } catch (Throwable $e) {
                Storage::disk($disk)->delete($filePath);

                throw $e;
            }

            return $attachment;
        });
    }

    public function storeFromPath(Ticket $ticket, string $filePath, string $fileName, string $mimeType, int $fileSize, Model $uploadedBy, ?TicketComment $comment = null): TicketAttachment
    {
        // Locked before the file is written, so that a ticket being erased does
        // not leave the file behind.
        return $ticket->getConnection()->transaction(function () use ($ticket, $filePath, $fileName, $mimeType, $fileSize, $uploadedBy, $comment): TicketAttachment {
            $ticket->lockedCopy();

            $disk = config('help-desk.ticket.attachment_disk', 'local');
            $storagePath = config('help-desk.ticket.attachment_path', 'help-desk/attachments');

            // A generated name, as in store(): the source's basename can repeat
            // (tempnam() on Windows has ~65k names), overwriting an earlier file.
            $extension = pathinfo($filePath, PATHINFO_EXTENSION);
            $destination = $storagePath.'/'.$ticket->uuid.'/'.Str::random(40).($extension === '' ? '' : '.'.$extension);

            if (! Storage::disk($disk)->put($destination, file_get_contents($filePath))) {
                throw new RuntimeException("Could not store the attachment on disk {$disk}.");
            }

            try {
                $attachment = TicketAttachment::create([
                    'ticket_id' => $ticket->id,
                    'comment_id' => $comment?->id,
                    'uploaded_by_type' => $uploadedBy->getMorphClass(),
                    'uploaded_by_id' => $uploadedBy->getKey(),
                    'file_name' => $fileName,
                    'file_path' => $destination,
                    'disk' => $disk,
                    'mime_type' => $mimeType,
                    'file_size' => $fileSize,
                    'metadata' => ['uploader' => TicketAttachment::snapshotOf($uploadedBy)],
                ]);

                event(new AttachmentAdded($ticket, $attachment));
            } catch (Throwable $e) {
                Storage::disk($disk)->delete($destination);

                throw $e;
            }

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
     * Delete the files kept for an email that no ticket uses.
     */
    public function deleteUnusedInbound(InboundEmail $inboundEmail): void
    {
        foreach ($inboundEmail->attachments ?? [] as $file) {
            if (isset($file['disk'], $file['path'])
                && ! TicketAttachment::where('disk', $file['disk'])->where('file_path', $file['path'])->exists()) {
                Storage::disk($file['disk'])->delete($file['path']);
            }
        }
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
