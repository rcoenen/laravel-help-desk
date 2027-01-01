<?php

namespace JeffersonGoncalves\HelpDesk\Mail\Drivers;

use Carbon\CarbonInterface;
use Generator;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use JeffersonGoncalves\HelpDesk\Contracts\VerifiesSender;
use JeffersonGoncalves\HelpDesk\Exceptions\EmailContentLockedException;
use JeffersonGoncalves\HelpDesk\Exceptions\EmailProcessingException;
use JeffersonGoncalves\HelpDesk\Models\EmailChannel;
use JeffersonGoncalves\HelpDesk\Models\InboundEmail;

class ResendDriver implements VerifiesSender
{
    public function poll(EmailChannel $channel): array
    {
        // Resend uses webhooks, not polling
        return [];
    }

    public function getDriverName(): string
    {
        return 'resend';
    }

    public function testConnection(EmailChannel $channel): array
    {
        return ['success' => true, 'message' => 'Webhook-based driver — nothing to test until a webhook is received.'];
    }

    /**
     * Parse the webhook payload from Resend.
     *
     * Note: Resend webhooks do NOT include the email body or attachment content.
     * Only metadata is sent. The body must be fetched via the Resend API.
     */
    public function parseWebhookPayload(array $payload): array
    {
        $data = $payload['data'] ?? $payload;

        return [
            'message_id' => $data['message_id'] ?? null,
            'email_id' => $data['email_id'] ?? null,
            'in_reply_to' => null, // Not available in webhook, must be fetched via API
            'references' => null,
            'from' => $data['from'] ?? null,
            'to_addresses' => $data['to'] ?? [],
            'cc_addresses' => $data['cc'] ?? [],
            'received_for' => $data['received_for'] ?? [],
            'received_at' => $data['created_at'] ?? null,
            'subject' => $data['subject'] ?? null,
            'text_body' => null, // Must be fetched via Resend API
            'html_body' => null, // Must be fetched via Resend API
            'attachments_metadata' => $data['attachments'] ?? [],
            'raw_payload' => $payload,
        ];
    }

    /**
     * The emails received since a moment, over all pages, in the shape of
     * parseWebhookPayload().
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function listReceived(string $apiKey, CarbonInterface $since): Generator
    {
        $items = $this->paged('emails/receiving', $apiKey, [
            'start_date' => $since->copy()->utc()->toIso8601ZuluString(),
        ]);

        foreach ($items as $item) {
            yield $this->parseWebhookPayload(['data' => $item + ['email_id' => $item['id']]]);
        }
    }

    /**
     * Fetch the full email content from the Resend API.
     *
     * Resend webhooks only contain metadata. This method fetches
     * the full email body and headers from the Resend Received Emails API.
     *
     * @throws EmailContentLockedException when the provider keeps it back
     * @throws EmailProcessingException
     */
    public function fetchEmailContent(string $emailId, string $apiKey): array
    {
        $data = $this->get("emails/receiving/{$emailId}", $apiKey);
        $headers = $this->normalizeHeaders($data['headers'] ?? []);

        return [
            'text_body' => $data['text'] ?? null,
            'html_body' => $data['html'] ?? null,
            'headers' => $headers,
            'authentication' => $data['authentication'] ?? null,
            'authenticated_sender' => $data['from'] ?? null,
            'in_reply_to' => $this->headerAsString($headers, 'in-reply-to'),
            'references' => $this->headerAsString($headers, 'references'),
            'message_id' => $data['message_id'] ?? $this->headerAsString($headers, 'message-id'),
            // Two From headers become a list, which is not one sender.
            'from' => $this->headerAsString($headers, 'from', ', ') ?? $data['from'] ?? null,
            'to_addresses' => $data['to'] ?? [],
            'cc_addresses' => $data['cc'] ?? [],
            'received_for' => $data['received_for'] ?? [],
            // Null when the answer does not say, which is not the same as none.
            'attachment_count' => is_array($data['attachments'] ?? null) ? count($data['attachments']) : null,
            'attachment_ids' => array_column($data['attachments'] ?? [], 'id'),
        ];
    }

    /**
     * DMARC passes, or the domain has no usable DMARC record ("gray") and its
     * own DKIM signature passes. Resend only says "pass" for a signature of
     * the domain in From. SPF is left out because forwarding breaks it.
     */
    public function senderIsVerified(InboundEmail $inboundEmail): bool
    {
        $dmarc = $inboundEmail->authentication['dmarc'] ?? null;

        return $dmarc === 'pass'
            || ($dmarc === 'gray' && ($inboundEmail->authentication['dkim'] ?? null) === 'pass');
    }

    /**
     * The attachments of an email, each with a temporary download_url.
     *
     * @return list<array<string, mixed>>
     *
     * @throws EmailProcessingException
     */
    public function fetchAttachments(string $emailId, string $apiKey): array
    {
        return iterator_to_array($this->paged("emails/receiving/{$emailId}/attachments", $apiKey), false);
    }

    /**
     * Download an attachment to a file, given a download_url.
     *
     * @throws EmailProcessingException
     */
    public function downloadAttachment(string $url, string $destination): void
    {
        // The address is signed by itself; the API key has no business there.
        $response = Http::timeout(60)->sink($destination)->get($url);

        if (! $response->successful()) {
            throw EmailProcessingException::parsingFailed(
                "Failed to download an attachment from Resend: {$response->status()}"
            );
        }
    }

    /**
     * Whether Resend refuses the content because the account was over its quota
     * when the email arrived. Documented as 403 "email_above_quota".
     */
    protected function contentIsLocked(Response $response): bool
    {
        return $response->json('name') === 'email_above_quota';
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    protected function get(string $path, string $apiKey, array $query = []): array
    {
        $response = Http::withToken($apiKey)
            ->timeout(30)
            ->retry(3, 1000, fn ($exception): bool => $exception instanceof RequestException
                && $exception->response->status() === 429, throw: false)
            ->get("https://api.resend.com/{$path}", $query);

        if ($this->contentIsLocked($response)) {
            throw new EmailContentLockedException('Resend keeps the content back: the account was over its quota.');
        }

        $data = $response->json();

        if (! $response->successful() || ! is_array($data)) {
            throw EmailProcessingException::parsingFailed(
                "Failed to fetch {$path} from the Resend API: {$response->status()}"
            );
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return Generator<int, array<string, mixed>>
     */
    protected function paged(string $path, string $apiKey, array $query = []): Generator
    {
        $after = null;

        do {
            $page = $this->get($path, $apiKey, array_filter(['limit' => 100, 'after' => $after] + $query));
            $items = $page['data'] ?? null;

            if (! is_array($items)) {
                throw EmailProcessingException::parsingFailed("The Resend API gave no list for {$path}.");
            }

            yield from array_values($items);

            $last = $items === [] ? null : (end($items)['id'] ?? null);
            $hasMore = (bool) ($page['has_more'] ?? false);

            // Stopping quietly here would pass for a complete list.
            if ($hasMore && ($last === null || $last === $after)) {
                throw EmailProcessingException::parsingFailed("The Resend API gave no way to the next page of {$path}.");
            }

            $after = $last;
        } while ($hasMore);
    }

    /**
     * Verify the webhook signature using Svix headers.
     */
    public function verifyWebhookSignature(string $payload, array $headers, string $secret): bool
    {
        $svixId = $headers['svix-id'] ?? null;
        $svixTimestamp = $headers['svix-timestamp'] ?? null;
        $svixSignature = $headers['svix-signature'] ?? null;

        if (! $svixId || ! $svixTimestamp || ! $svixSignature) {
            return false;
        }

        $signedContent = "{$svixId}.{$svixTimestamp}.{$payload}";

        // The secret may be prefixed with "whsec_"
        $secretBytes = base64_decode(
            str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret
        );

        $expectedSignature = base64_encode(
            hash_hmac('sha256', $signedContent, $secretBytes, true)
        );

        // Svix may send multiple signatures separated by spaces
        $signatures = explode(' ', $svixSignature);

        foreach ($signatures as $sig) {
            $parts = explode(',', $sig, 2);
            $sigValue = $parts[1] ?? $parts[0];

            if (hash_equals($expectedSignature, $sigValue)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resend gives an object with lowercase names. A repeated header is a JSON
     * array in a string, and a date a quoted JSON string. In a list of names and
     * values it is there several times. Every value is kept, in the order given:
     * that order tells what our own server wrote from what the sender did.
     *
     * @return array<string, string|list<string>>
     */
    protected function normalizeHeaders(array $headers): array
    {
        $normalized = [];

        foreach ($headers as $name => $value) {
            if (is_array($value) && isset($value['name'])) {
                [$name, $value] = [$value['name'], $value['value'] ?? ''];
            }

            if (is_string($value) && preg_match('/^\s*["\[]/', $value)) {
                $decoded = json_decode($value, true);
                $value = is_string($decoded) || (is_array($decoded) && array_is_list($decoded)) ? $decoded : $value;
            }

            $name = strtolower(trim((string) $name));
            $normalized[$name] = array_key_exists($name, $normalized)
                ? [...(array) $normalized[$name], ...(array) $value]
                : $value;
        }

        return $normalized;
    }

    /** @param  array<string, mixed>  $headers */
    protected function headerAsString(array $headers, string $name, string $glue = ' '): ?string
    {
        $value = $headers[$name] ?? null;

        if (is_array($value)) {
            $value = implode($glue, array_filter($value, 'is_string'));
        }

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
