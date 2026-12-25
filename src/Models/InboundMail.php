<?php

namespace JeffersonGoncalves\HelpDesk\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use JeffersonGoncalves\HelpDesk\Concerns\UsesHelpDeskConnection;

/**
 * An email as the sender wrote it, however many copies of it arrived.
 *
 * @property int $id
 * @property string $mail_key
 * @property int|null $email_channel_id
 * @property int|null $ticket_id
 * @property int|null $comment_id
 * @property bool $opened_ticket
 * @property Carbon|null $received_at
 * @property Carbon|null $processed_at
 * @property Carbon|null $erased_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read EmailChannel|null $emailChannel
 * @property-read Ticket|null $ticket
 * @property-read TicketComment|null $comment
 * @property-read Collection<int, InboundEmail> $arrivals
 */
class InboundMail extends Model
{
    use UsesHelpDeskConnection;

    protected $table = 'help_desk_inbound_mails';

    protected $fillable = [
        'mail_key',
        'email_channel_id',
        'ticket_id',
        'comment_id',
        'opened_ticket',
        'received_at',
        'processed_at',
        'erased_at',
    ];

    protected $casts = [
        'opened_ticket' => 'boolean',
        'received_at' => 'datetime',
        'processed_at' => 'datetime',
        'erased_at' => 'datetime',
    ];

    /** @return BelongsTo<EmailChannel, $this> */
    public function emailChannel(): BelongsTo
    {
        return $this->belongsTo(EmailChannel::class, 'email_channel_id');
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

    /** @return HasMany<InboundEmail, $this> */
    public function arrivals(): HasMany
    {
        return $this->hasMany(InboundEmail::class, 'inbound_mail_id');
    }
}
