<?php

namespace JeffersonGoncalves\HelpDesk\Services;

use JeffersonGoncalves\HelpDesk\Events\TicketErased;
use JeffersonGoncalves\HelpDesk\Models\InboundEmail;
use JeffersonGoncalves\HelpDesk\Models\InboundMail;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketAttachment;
use RuntimeException;

class TicketEraser
{
    public function __construct(
        protected FileEraser $files,
        protected InboundEmailService $inboundEmails,
        protected AttachmentService $attachments,
    ) {}

    /**
     * Erase a ticket for good, soft-deleted or not: its rows, the inbound
     * emails it came from and its stored files.
     *
     * The rows go in one transaction, together with saving the list of files.
     * The files follow after the outermost commit, so rolling back erases
     * nothing. A file that fails stays listed for help-desk:erase-files.
     *
     * @param  string|null  $context  Names the ticket in the list of files; its reference number by default.
     * @param  bool  $onlyIfDeleted  Leave a ticket alone that someone restored in the meantime.
     * @return bool Whether the ticket was there and is erased.
     */
    public function erase(Ticket $ticket, ?string $context = null, bool $onlyIfDeleted = false): bool
    {
        $connection = $ticket->getConnection();

        return $connection->transaction(function () use ($connection, $ticket, $context, $onlyIfDeleted): bool {
            // Locked before its files are read, so that nobody can attach
            // another one in between.
            /** @var Ticket|null $locked */
            $locked = $ticket->newQueryWithoutScopes()->lockForUpdate()->find($ticket->getKey());

            if ($locked === null || ($onlyIfDeleted && ! $locked->trashed())) {
                return false;
            }

            $id = $locked->id;
            $reference = $locked->reference_number;

            $batch = $this->files->schedule($this->files($locked), $context ?? $reference);

            $this->eraseInboundEmails($locked);
            $this->eraseRows($locked);

            $connection->afterCommit(function () use ($id, $reference, $batch): void {
                try {
                    event(new TicketErased($id, $reference, $batch));
                } finally {
                    $this->files->work($batch);
                }
            });

            return true;
        });
    }

    /**
     * What the ticket has in storage: every attachment, and then its own
     * folder and those of its emails, for a file that lost its row.
     *
     * @return list<array{disk: string, path: string, is_directory: bool}>
     */
    public function files(Ticket $ticket): array
    {
        $attachments = $ticket->attachments()->get()
            ->filter(fn (TicketAttachment $attachment): bool => filled($attachment->file_path));

        $files = $attachments->map(fn (TicketAttachment $attachment): array => [
            'disk' => $attachment->disk,
            'path' => $attachment->file_path,
            'is_directory' => false,
        ]);

        // Without a uuid the path would be the folder of all tickets.
        $folders = blank($ticket->uuid) ? collect() : $attachments->pluck('disk')
            ->push(config('help-desk.ticket.attachment_disk', 'local'))
            ->unique()
            ->map(fn (string $disk): array => [
                'disk' => $disk,
                'path' => config('help-desk.ticket.attachment_path', 'help-desk/attachments').'/'.$ticket->uuid,
                'is_directory' => true,
            ]);

        $inbound = $attachments
            ->map(fn (TicketAttachment $attachment): array => [
                'disk' => $attachment->disk,
                'path' => (string) $this->attachments->inboundDirectoryOf($attachment),
                'is_directory' => true,
            ])
            ->where('path', '!=', '')
            ->unique();

        return array_values([...$files->all(), ...$folders->all(), ...$inbound->all()]);
    }

    /**
     * The original of a mail holds its full text, and the database only
     * unlinks it when the ticket goes. The row is emptied, not deleted, or a
     * provider that still lists the mail would bring it back.
     */
    protected function eraseInboundEmails(Ticket $ticket): void
    {
        $comments = $ticket->comments()->withTrashed();

        $linked = InboundEmail::query()
            ->where('ticket_id', $ticket->getKey())
            ->orWhereIn('comment_id', (clone $comments)->select('id'))
            // Another copy of the same email, which can still be on hold.
            ->orWhereIn('inbound_mail_id', InboundMail::query()->where('ticket_id', $ticket->getKey())->select('id'))
            ->get();

        // Before provider ids were kept, an email whose processing stopped
        // halfway was never linked, but the ticket or reply made from it carries
        // its message id. That id was unique then, and is not any more: when a
        // linked email has it, that is the one and the other is someone else's.
        $halfway = InboundEmail::query()
            ->whereNull('provider_id')
            ->whereNull('ticket_id')
            ->whereNull('comment_id')
            ->whereIn('message_id', (clone $comments)
                ->whereNotNull('email_message_id')
                ->pluck('email_message_id')
                ->push($ticket->email_message_id)
                ->filter()
                ->diff($linked->pluck('message_id'))
                ->values())
            ->get();

        $linked->concat($halfway)
            ->each(fn (InboundEmail $inboundEmail) => $this->inboundEmails->erase($inboundEmail));
    }

    /**
     * Row by table rather than left to the foreign keys, which not every
     * database enforces.
     */
    protected function eraseRows(Ticket $ticket): void
    {
        $ticket->attachments()->delete();
        $ticket->feedback()->delete();
        $ticket->watchers()->delete();
        $ticket->history()->delete();
        $ticket->comments()->withTrashed()->forceDelete();

        $ticket->getConnection()
            ->table('help_desk_ticket_automations_applied')
            ->where('ticket_id', $ticket->getKey())
            ->delete();

        // A listener on the model can refuse; then everything has to stay.
        if (! $ticket->forceDelete()) {
            throw new RuntimeException("Ticket [{$ticket->reference_number}] could not be erased.");
        }
    }
}
