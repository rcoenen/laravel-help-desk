<?php

namespace JeffersonGoncalves\HelpDesk\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use JeffersonGoncalves\HelpDesk\Events\InboundEmailLocked;
use JeffersonGoncalves\HelpDesk\Events\InboundEmailReceived;
use JeffersonGoncalves\HelpDesk\Exceptions\EmailContentLockedException;
use JeffersonGoncalves\HelpDesk\Exceptions\EmailProcessingException;
use JeffersonGoncalves\HelpDesk\Mail\ChannelResolver;
use JeffersonGoncalves\HelpDesk\Mail\Drivers\ResendDriver;
use JeffersonGoncalves\HelpDesk\Mail\EmailParser;
use JeffersonGoncalves\HelpDesk\Models\InboundEmail;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

/**
 * Gets the content of an email whose arrival is recorded, and hands it over to
 * be processed.
 */
class InboundEmailFetcher
{
    protected const WAITING = ['pending', 'failed', 'locked'];

    public function __construct(
        protected ResendDriver $resendDriver,
        protected EmailParser $emailParser,
        protected ChannelResolver $channelResolver,
        protected InboundEmailService $inboundEmailService,
        protected AttachmentService $attachmentService,
    ) {}

    /**
     * Never throws: what went wrong is kept on the row, which is retried by
     * help-desk:recover-inbound.
     */
    public function fetch(InboundEmail $inboundEmail): void
    {
        if (! $inboundEmail->awaitsContent() || ! in_array($inboundEmail->status, self::WAITING, true)) {
            return;
        }

        try {
            $content = $this->content($inboundEmail);
        } catch (EmailContentLockedException $e) {
            $this->markLocked($inboundEmail, $e->getMessage());

            return;
        } catch (Throwable $e) {
            // A locked email stays locked until the provider says otherwise.
            $this->waiting($inboundEmail)->where('status', '!=', 'locked')->update(['status' => 'failed']);
            $this->waiting($inboundEmail)->update(['error_message' => $e->getMessage()]);

            if ($inboundEmail->fresh()?->isErased()) {
                $this->attachmentService->deleteUnusedInbound($inboundEmail);
            }

            return;
        }

        $saved = $inboundEmail->getConnection()->transaction(function () use ($inboundEmail, $content): bool {
            $row = $this->waiting($inboundEmail)->lockForUpdate()->first();

            return $row !== null && $row->update([...$content, 'status' => 'pending', 'error_message' => null, 'fetched_at' => now()]);
        });

        $inboundEmail->refresh();

        if ($saved) {
            event(new InboundEmailReceived($inboundEmail));
        } elseif ($inboundEmail->isErased()) {
            // Erased while its files were on their way.
            $this->attachmentService->deleteUnusedInbound($inboundEmail);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function content(InboundEmail $inboundEmail): array
    {
        if ($inboundEmail->provider !== $this->resendDriver->getDriverName()) {
            throw EmailProcessingException::parsingFailed("No driver fetches email from \"{$inboundEmail->provider}\".");
        }

        $apiKey = (string) config('help-desk.email.inbound.resend.api_key');
        $emailId = (string) $inboundEmail->provider_id;

        $content = $this->inboundEmailService->withoutNullBytes($this->resendDriver->fetchEmailContent($emailId, $apiKey));
        $sender = $this->emailParser->parse(['from' => $content['from']]);
        $fit = $this->inboundEmailService->fit(...);

        $fields = [
            'message_id' => $fit($content['message_id']) ?? $inboundEmail->message_id,
            'in_reply_to' => $fit($content['in_reply_to']),
            'references' => $content['references'],
            // The header is what the sender check is about, so it replaces what
            // the announcement said, also when it names no single sender.
            'from_address' => $content['from'] === null ? $inboundEmail->from_address : $sender['from_address'],
            'from_name' => $inboundEmail->from_name ?? $fit($sender['from_name']),
            'to_addresses' => $content['to_addresses'] ?: $inboundEmail->to_addresses,
            'cc_addresses' => $content['cc_addresses'] ?: $inboundEmail->cc_addresses,
            'received_for' => $content['received_for'] ?: $inboundEmail->received_for,
            'text_body' => $content['text_body'],
            'html_body' => $content['html_body'],
            'headers' => $content['headers'],
            'authentication' => $content['authentication'],
            'attachments' => $this->attachments($inboundEmail, $apiKey, $content['attachment_count'], $content['attachment_ids']),
        ];

        // A From can be written so that the provider reads another address in
        // it than we do. Its verdict is then not about the one we store.
        $judged = $this->emailParser->parse(['from' => $content['authenticated_sender']])['from_address'];

        if (blank($judged) || strcasecmp($judged, (string) $fields['from_address']) !== 0) {
            $fields['authentication'] = null;
        }

        $named = (new InboundEmail($fields))->namedAddresses();
        $fields['email_channel_id'] = $this->channelResolver->resolve($named, $inboundEmail->provider)->id
            ?? $inboundEmail->email_channel_id;

        return $fields;
    }

    /**
     * Downloads every attachment, also one that is refused: its content is
     * part of what tells two emails apart. Fewer than the provider announced, or
     * others, is a failure, or the email would pass for complete without its files.
     *
     * @param  int|null  $count  as the content says, null when it does not
     * @param  list<string>  $ids  as the content says, as far as it does
     * @return list<array<string, mixed>>
     */
    protected function attachments(InboundEmail $inboundEmail, string $apiKey, ?int $count, array $ids): array
    {
        $expected = max((int) $inboundEmail->expected_attachments, (int) $count);

        if ($expected === 0 && $count === 0) {
            return [];
        }

        // The same one listed twice is one attachment.
        $items = collect($this->resendDriver->fetchAttachments((string) $inboundEmail->provider_id, $apiKey))
            ->unique(fn (array $item, int $index): string|int => $item['id'] ?? $index)
            ->values()
            ->all();

        if (count($items) < $expected) {
            throw EmailProcessingException::parsingFailed(count($items)." of {$expected} attachments are available.");
        }

        if (array_diff($ids, array_column($items, 'id')) !== []) {
            throw EmailProcessingException::parsingFailed('Not every announced attachment is available.');
        }

        $attachments = [];

        foreach ($items as $index => $item) {
            $file = tempnam(sys_get_temp_dir(), 'help-desk-');

            if ($file === false) {
                throw EmailProcessingException::parsingFailed('No temporary file for an attachment.');
            }

            try {
                $this->resendDriver->downloadAttachment((string) ($item['download_url'] ?? ''), $file);
                $attachments[] = $this->attachment($inboundEmail, $index, $item, $file);
            } finally {
                @unlink($file);
            }
        }

        return $attachments;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    protected function attachment(InboundEmail $inboundEmail, int $index, array $item, string $file): array
    {
        clearstatcache(true, $file);
        $size = (int) filesize($file);
        $name = $this->fileName($item, $index);
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        $attachment = [
            'name' => $name,
            'mime_type' => Str::limit(mime_content_type($file) ?: 'application/octet-stream', 128, ''),
            'size' => $size,
            'hash' => (string) hash_file('sha256', $file),
        ];

        if (! $this->attachmentService->isAllowedExtension($extension)) {
            return $attachment + ['refused' => 'type'];
        }

        if (! $this->attachmentService->isWithinSizeLimit((int) ceil($size / 1024))) {
            return $attachment + ['refused' => 'size'];
        }

        return $attachment + $this->attachmentService->putInbound($inboundEmail, $index, $file, $extension);
    }

    /** @param  array<string, mixed>  $item */
    protected function fileName(array $item, int $index): string
    {
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', (string) ($item['filename'] ?? '')) ?? '';
        $name = basename(str_replace('\\', '/', $name));
        $extension = pathinfo($name, PATHINFO_EXTENSION);

        // An image in the text often has no name at all.
        if ($extension === '') {
            $extension = MimeTypes::getDefault()->getExtensions((string) ($item['content_type'] ?? ''))[0] ?? '';
        }

        $base = pathinfo($name, PATHINFO_FILENAME);
        $base = mb_substr($base !== '' ? $base : 'attachment-'.($index + 1), 0, 200);

        return $extension === '' ? $base : $base.'.'.mb_substr($extension, 0, 20);
    }

    protected function markLocked(InboundEmail $inboundEmail, string $reason): void
    {
        $locked = $this->waiting($inboundEmail)
            ->where('status', '!=', 'locked')
            ->update(['status' => 'locked', 'error_message' => $reason]);

        $inboundEmail->refresh();

        if ($locked > 0) {
            event(new InboundEmailLocked($inboundEmail));
        }
    }

    /** @return Builder<InboundEmail> */
    protected function waiting(InboundEmail $inboundEmail): Builder
    {
        return InboundEmail::query()
            ->whereKey($inboundEmail->id)
            ->whereNull('fetched_at')
            ->whereIn('status', self::WAITING);
    }
}
