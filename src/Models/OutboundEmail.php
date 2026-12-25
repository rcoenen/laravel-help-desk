<?php

namespace JeffersonGoncalves\HelpDesk\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use JeffersonGoncalves\HelpDesk\Concerns\UsesHelpDeskConnection;

/**
 * A mail sent to a requester without an account. Their answer names its
 * message_id, which is how the answer finds the ticket.
 *
 * @property int $id
 * @property int $ticket_id
 * @property int|null $comment_id
 * @property string $message_id With the angle brackets, as in the header.
 * @property string $to_address In lower case.
 * @property string $kind
 * @property Carbon|null $dispatched_at When a confirmation was handed over; not kept for other kinds.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Ticket|null $ticket
 * @property-read TicketComment|null $comment
 */
class OutboundEmail extends Model
{
    use UsesHelpDeskConnection;

    public const KIND_CREATED = 'created';

    public const KIND_CONFIRMATION = 'confirmation';

    public const KIND_REPLY = 'reply';

    public const KIND_COMMENT_NOTICE = 'comment_notice';

    public const KIND_STATUS = 'status';

    public const KIND_CLOSED = 'closed';

    protected $table = 'help_desk_outbound_emails';

    protected $fillable = [
        'ticket_id',
        'comment_id',
        'message_id',
        'to_address',
        'kind',
        'dispatched_at',
    ];

    protected $casts = [
        'dispatched_at' => 'datetime',
    ];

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

    public function setToAddressAttribute(string $value): void
    {
        $this->attributes['to_address'] = mb_strtolower(trim($value));
    }

    /**
     * Random, so that naming one proves the sender has seen the mail.
     */
    public static function newMessageId(string $fromAddress): string
    {
        $domain = substr((string) strrchr($fromAddress, '@'), 1)
            ?: (parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost');

        return sprintf('<%s@%s>', bin2hex(random_bytes(20)), $domain);
    }
}
