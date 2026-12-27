<?php

namespace JeffersonGoncalves\HelpDesk\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use JeffersonGoncalves\HelpDesk\Concerns\UsesHelpDeskConnection;
use JeffersonGoncalves\HelpDesk\Database\Factories\InboundEmailFactory;
use JeffersonGoncalves\HelpDesk\Mail\AddressList;

/**
 * @property int $id
 * @property int|null $email_channel_id
 * @property string|null $provider
 * @property string|null $provider_id
 * @property int|null $inbound_mail_id
 * @property string|null $mail_key
 * @property string|null $message_id
 * @property string|null $in_reply_to
 * @property string|null $references
 * @property string|null $from_address
 * @property string|null $from_name
 * @property array|null $to_addresses
 * @property array|null $cc_addresses
 * @property array|null $received_for
 * @property array<string, string|list<string>>|null $headers
 * @property array<string, string>|null $authentication
 * @property list<array{name: string, mime_type: string, size: int, hash: string, disk?: string, path?: string, refused?: string}>|null $attachments
 * @property int|null $expected_attachments How many the provider announced.
 * @property list<string>|null $follow_up What still has to happen after processing. See InboundFollowUp.
 * @property string|null $arrived_at_hash Set on an erased row only.
 * @property string|null $subject
 * @property string|null $text_body
 * @property string|null $html_body
 * @property string|null $raw_payload
 * @property int|null $ticket_id
 * @property int|null $comment_id
 * @property string $status
 * @property string|null $error_message
 * @property int $attempts
 * @property Carbon|null $received_at
 * @property Carbon|null $fetched_at
 * @property Carbon|null $next_attempt_at
 * @property Carbon|null $gave_up_at
 * @property Carbon|null $recovered_at
 * @property Carbon|null $erased_at
 * @property Carbon|null $released_at
 * @property Carbon|null $processed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read EmailChannel|null $emailChannel
 * @property-read InboundMail|null $mail
 * @property-read Ticket|null $ticket
 * @property-read TicketComment|null $comment
 */
class InboundEmail extends Model
{
    use HasFactory, UsesHelpDeskConnection;

    protected $table = 'help_desk_inbound_emails';

    protected $fillable = [
        'email_channel_id',
        'provider',
        'provider_id',
        'inbound_mail_id',
        'mail_key',
        'message_id',
        'in_reply_to',
        'references',
        'from_address',
        'from_name',
        'to_addresses',
        'cc_addresses',
        'received_for',
        'headers',
        'authentication',
        'attachments',
        'expected_attachments',
        'follow_up',
        'arrived_at_hash',
        'subject',
        'text_body',
        'html_body',
        'raw_payload',
        'ticket_id',
        'comment_id',
        'status',
        'error_message',
        'processed_at',
        'received_at',
        'fetched_at',
        'attempts',
        'next_attempt_at',
        'gave_up_at',
        'recovered_at',
        'erased_at',
        'released_at',
    ];

    protected $attributes = [
        'attempts' => 0,
    ];

    protected $casts = [
        'to_addresses' => 'array',
        'cc_addresses' => 'array',
        'received_for' => 'array',
        'headers' => 'array',
        'authentication' => 'array',
        'attachments' => 'array',
        'expected_attachments' => 'integer',
        'follow_up' => 'array',
        'attempts' => 'integer',
        'processed_at' => 'datetime',
        'received_at' => 'datetime',
        'fetched_at' => 'datetime',
        'next_attempt_at' => 'datetime',
        'gave_up_at' => 'datetime',
        'recovered_at' => 'datetime',
        'erased_at' => 'datetime',
        'released_at' => 'datetime',
    ];

    protected static function newFactory(): InboundEmailFactory
    {
        return InboundEmailFactory::new();
    }

    /** @return BelongsTo<EmailChannel, $this> */
    public function emailChannel(): BelongsTo
    {
        return $this->belongsTo(EmailChannel::class, 'email_channel_id');
    }

    /** @return BelongsTo<InboundMail, $this> */
    public function mail(): BelongsTo
    {
        return $this->belongsTo(InboundMail::class, 'inbound_mail_id');
    }

    /** @return BelongsTo<Ticket, $this> */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'ticket_id');
    }

    /** @return BelongsTo<TicketComment, $this> */
    public function comment(): BelongsTo
    {
        return $this->belongsTo(TicketComment::class, 'comment_id');
    }

    /** @param Builder<static> $query */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending');
    }

    /** @param Builder<static> $query */
    public function scopeProcessed(Builder $query): Builder
    {
        return $query->where('status', 'processed');
    }

    /** @param Builder<static> $query */
    public function scopeFailed(Builder $query): Builder
    {
        return $query->where('status', 'failed');
    }

    /**
     * Mails over the daily limit, which wait for someone to release them.
     *
     * @param  Builder<static>  $query
     */
    public function scopeHeld(Builder $query): Builder
    {
        return $query->where('status', 'held');
    }

    /**
     * Every email someone may have to look at: held, locked, failed, still
     * waiting after an hour, or processed with a step that was given up on.
     *
     * @param  Builder<static>  $query
     */
    public function scopeUnfinished(Builder $query): Builder
    {
        return $query->where(fn (Builder $query) => $query
            ->whereIn('status', ['held', 'locked', 'failed'])
            ->orWhere(fn (Builder $query) => $query->where('status', 'pending')->where('created_at', '<', now()->subHour()))
            ->orWhere(fn (Builder $query) => $query->where('status', 'processed')->whereNotNull('follow_up')->whereNotNull('gave_up_at')));
    }

    public function markProcessed(?int $ticketId = null, ?int $commentId = null): void
    {
        $this->update([
            'status' => 'processed',
            'ticket_id' => $ticketId,
            'comment_id' => $commentId,
            'error_message' => null,
            'processed_at' => now(),
        ]);
    }

    public function markFailed(string $errorMessage): void
    {
        $this->update([
            'status' => 'failed',
            'error_message' => $errorMessage,
        ]);
    }

    /**
     * Kept without a ticket until someone opens it: the sender is over the
     * daily limit. See InboundEmailService::release().
     */
    public function markHeld(string $reason): void
    {
        $this->update(['status' => 'held', 'error_message' => $reason]);
    }

    public function markIgnored(): void
    {
        $this->update([
            'status' => 'ignored',
            'processed_at' => now(),
        ]);
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isProcessed(): bool
    {
        return $this->status === 'processed';
    }

    public function isHeld(): bool
    {
        return $this->status === 'held';
    }

    public function isErased(): bool
    {
        return $this->erased_at !== null;
    }

    /**
     * Whether only the announcement of this email is here, not yet its text.
     */
    public function awaitsContent(): bool
    {
        return $this->provider !== null && $this->fetched_at === null;
    }

    /**
     * One header by name, whatever its case. A repeated one gives the first.
     */
    public function header(string $name): ?string
    {
        foreach ($this->headers ?? [] as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0) {
                $value = is_array($value) ? ($value[0] ?? null) : $value;

                return is_scalar($value) ? (string) $value : null;
            }
        }

        return null;
    }

    /**
     * Where this copy was delivered.
     *
     * @return list<string>
     */
    public function arrivedAt(): array
    {
        $addresses = AddressList::parse($this->received_for) ?: AddressList::parse($this->to_addresses);
        sort($addresses);

        return $addresses;
    }

    /**
     * The same as a hash, which outlives erasing: it tells a copy of an erased
     * email at another address from the same text sent again. Null when unknown.
     */
    public function arrivedAtHash(): ?string
    {
        if ($this->isErased()) {
            return $this->arrived_at_hash;
        }

        $addresses = $this->arrivedAt();

        return $addresses === [] ? null : hash('sha256', implode(',', $addresses));
    }

    /**
     * Every address the email names: what the sender wrote and where this copy
     * was delivered.
     *
     * @return list<string>
     */
    public function namedAddresses(): array
    {
        return AddressList::parse([
            $this->headers['to'] ?? null,
            $this->headers['cc'] ?? null,
            $this->to_addresses,
            $this->cc_addresses,
            $this->received_for,
        ]);
    }
}
