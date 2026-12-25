<?php

namespace JeffersonGoncalves\HelpDesk\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use JeffersonGoncalves\HelpDesk\Concerns\UsesHelpDeskConnection;
use JeffersonGoncalves\HelpDesk\Database\Factories\EmailChannelFactory;
use JeffersonGoncalves\HelpDesk\Mail\AddressList;

/**
 * @property int $id
 * @property int|null $department_id
 * @property string $name
 * @property string $driver
 * @property string $email_address
 * @property int $priority
 * @property array $settings
 * @property bool $is_active
 * @property Carbon|null $last_polled_at
 * @property string|null $last_error
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Department|null $department
 * @property-read Collection<int, InboundEmail> $inboundEmails
 */
class EmailChannel extends Model
{
    use HasFactory, UsesHelpDeskConnection;

    protected $table = 'help_desk_email_channels';

    protected $fillable = [
        'department_id',
        'name',
        'driver',
        'email_address',
        'priority',
        'settings',
        'is_active',
        'last_polled_at',
        'last_error',
    ];

    protected $attributes = [
        'priority' => 0,
    ];

    protected $casts = [
        'priority' => 'integer',
        'settings' => 'encrypted:array',
        'is_active' => 'boolean',
        'last_polled_at' => 'datetime',
    ];

    protected static function newFactory(): EmailChannelFactory
    {
        return EmailChannelFactory::new();
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    /** @return HasMany<InboundEmail, $this> */
    public function inboundEmails(): HasMany
    {
        return $this->hasMany(InboundEmail::class, 'email_channel_id');
    }

    /**
     * Every address that belongs to this channel, in lowercase: its own and
     * those in `aliases` of its settings, such as a public address that is
     * forwarded to it.
     *
     * @return list<string>
     */
    public function addresses(): array
    {
        return array_values(array_unique([
            mb_strtolower(trim($this->email_address)),
            ...AddressList::parse($this->settings['aliases'] ?? null),
        ]));
    }

    /** @param Builder<static> $query */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** @param Builder<static> $query */
    public function scopeByDriver(Builder $query, string $driver): Builder
    {
        return $query->where('driver', $driver);
    }

    public function markPolled(): void
    {
        $this->update([
            'last_polled_at' => now(),
            'last_error' => null,
        ]);
    }

    public function markError(string $error): void
    {
        $this->update([
            'last_error' => $error,
        ]);
    }
}
