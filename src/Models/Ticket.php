<?php

namespace JeffersonGoncalves\HelpDesk\Models;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JeffersonGoncalves\HelpDesk\Concerns\ResolvesMorphedIdentity;
use JeffersonGoncalves\HelpDesk\Concerns\UsesHelpDeskConnection;
use JeffersonGoncalves\HelpDesk\Database\Factories\TicketFactory;
use JeffersonGoncalves\HelpDesk\Enums\CommentType;
use JeffersonGoncalves\HelpDesk\Enums\TicketPriority;
use JeffersonGoncalves\HelpDesk\Enums\TicketStatus;
use JeffersonGoncalves\HelpDesk\Exceptions\TicketNotFoundException;
use JeffersonGoncalves\HelpDesk\Support\StoredFiles;
use Throwable;

/**
 * @property int $id
 * @property string $uuid
 * @property string $reference_number
 * @property int $department_id
 * @property int|null $category_id
 * @property string|null $user_type
 * @property int|null $user_id
 * @property string|null $assigned_to_type
 * @property int|null $assigned_to_id
 * @property string $title
 * @property string $description
 * @property TicketStatus $status
 * @property TicketPriority $priority
 * @property string $source
 * @property string|null $app_key
 * @property string|null $company_id
 * @property string|null $about_type
 * @property string|null $about_id
 * @property-read string|null $company_name
 * @property-read string|null $app_name
 * @property string|null $email_message_id
 * @property Carbon|null $closed_at
 * @property Carbon|null $due_at
 * @property Carbon|null $last_replied_at
 * @property int|null $requester_seen_comment_id
 * @property Carbon|null $requester_seen_at
 * @property int|null $sla_policy_id
 * @property Carbon|null $first_response_at
 * @property Carbon|null $sla_first_response_due_at
 * @property Carbon|null $sla_resolution_due_at
 * @property Carbon|null $sla_paused_at
 * @property int $total_sla_paused_minutes
 * @property Carbon|null $sla_first_response_breached_at
 * @property Carbon|null $sla_resolution_breached_at
 * @property array|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Model|null $user
 * @property string|null $requester_name
 * @property string|null $requester_email
 * @property-read Model|null $assignedTo
 * @property-read Model|null $about
 * @property-read Department $department
 * @property-read Category|null $category
 * @property-read SlaPolicy|null $slaPolicy
 * @property-read Collection<int, TicketComment> $comments
 * @property-read Collection<int, TicketAttachment> $attachments
 * @property-read Collection<int, TicketHistory> $history
 * @property-read Collection<int, TicketWatcher> $watchers
 * @property-read TicketFeedback|null $feedback
 */
class Ticket extends Model
{
    use HasFactory, ResolvesMorphedIdentity, SoftDeletes, UsesHelpDeskConnection;

    /**
     * The columns a list may be sorted by. See assertSortable().
     *
     * @var list<string>
     */
    public const SORTABLE = ['created_at', 'last_replied_at', 'priority', 'status'];

    protected $table = 'help_desk_tickets';

    /** @var (Closure(Ticket, object, bool): string)|null */
    protected static ?Closure $notificationUrlResolver = null;

    /**
     * Matches the column's DB-level default so a freshly-built instance
     * behaves the same as one reloaded from the database, without requiring
     * a refresh() first.
     */
    protected $attributes = [
        'total_sla_paused_minutes' => 0,
    ];

    protected $fillable = [
        'uuid',
        'reference_number',
        'department_id',
        'category_id',
        'user_type',
        'user_id',
        'requester_email',
        'requester_name',
        'assigned_to_type',
        'assigned_to_id',
        'title',
        'description',
        'status',
        'priority',
        'source',
        'app_key',
        'company_id',
        'about_type',
        'about_id',
        'email_message_id',
        'closed_at',
        'due_at',
        'last_replied_at',
        'requester_seen_comment_id',
        'requester_seen_at',
        'sla_policy_id',
        'first_response_at',
        'sla_first_response_due_at',
        'sla_resolution_due_at',
        'sla_paused_at',
        'total_sla_paused_minutes',
        'sla_first_response_breached_at',
        'sla_resolution_breached_at',
        'metadata',
    ];

    protected $casts = [
        'status' => TicketStatus::class,
        'priority' => TicketPriority::class,
        'metadata' => 'array',
        'closed_at' => 'datetime',
        'due_at' => 'datetime',
        'last_replied_at' => 'datetime',
        'requester_seen_comment_id' => 'integer',
        'requester_seen_at' => 'datetime',
        'first_response_at' => 'datetime',
        'sla_first_response_due_at' => 'datetime',
        'sla_resolution_due_at' => 'datetime',
        'sla_paused_at' => 'datetime',
        'total_sla_paused_minutes' => 'integer',
        'sla_first_response_breached_at' => 'datetime',
        'sla_resolution_breached_at' => 'datetime',
    ];

    protected static function newFactory(): TicketFactory
    {
        return TicketFactory::new();
    }

    protected static function booted(): void
    {
        // Opt-in, so the central application that handles every application's
        // tickets is unaffected. The config is read per query rather than at
        // boot, which keeps it testable and honours a runtime change.
        static::addGlobalScope('helpDeskApp', function (Builder $query): void {
            $key = config('help-desk.app.key');

            if ($key !== null && config('help-desk.scope_to_app', false)) {
                $query->where($query->getModel()->getTable().'.app_key', $key);
            }
        });

        static::creating(function (Ticket $ticket) {
            if ($ticket->app_key === null) {
                $ticket->app_key = config('help-desk.app.key');
            }

            if ($ticket->app_key !== null) {
                // The central application has no configuration describing the
                // applications it serves, so the label travels with the ticket.
                $ticket->metadata = array_merge($ticket->metadata ?? [], [
                    'app' => array_filter([
                        'name' => config('help-desk.app.name'),
                    ], fn ($value) => filled($value)),
                ]);
            }

            if (empty($ticket->uuid)) {
                $ticket->uuid = (string) Str::uuid();
            }

            if (empty($ticket->status)) {
                $ticket->status = config('help-desk.ticket.default_status', 'open');
            }

            if (empty($ticket->priority)) {
                $ticket->priority = config('help-desk.ticket.default_priority', 'medium');
            }

            if (empty($ticket->reference_number)) {
                // Temporary unique placeholder. The definitive reference number
                // is derived from the auto-incremented primary key in the
                // "created" hook, which avoids the race condition that occurs
                // when concurrent inserts read the same "last id" value.
                $ticket->reference_number = 'TMP-'.Str::random(24);
            }
        });

        static::created(function (Ticket $ticket) {
            if (str_starts_with((string) $ticket->reference_number, 'TMP-')) {
                $ticket->reference_number = static::generateReferenceNumber($ticket->id);
                $ticket->saveQuietly();
            }
        });
    }

    public static function generateReferenceNumber(int $id): string
    {
        $prefix = config('help-desk.ticket.reference_prefix', 'HD');

        return sprintf('%s-%05d', $prefix, $id);
    }

    public function user(): MorphTo
    {
        return $this->morphTo('user');
    }

    /**
     * The requester, or null when their model is not installed here.
     */
    public function requester(): ?Model
    {
        return $this->resolveMorphed('user', 'user_type');
    }

    public function requesterName(): ?string
    {
        return $this->attributes['requester_name']
            ?? $this->snapshotField('user', 'user_type', 'requester', 'name');
    }

    public function requesterEmail(): ?string
    {
        return $this->attributes['requester_email']
            ?? $this->snapshotField('user', 'user_type', 'requester', 'email');
    }

    public function getRequesterNameAttribute(): ?string
    {
        return $this->requesterName();
    }

    public function getRequesterEmailAttribute(): ?string
    {
        return $this->requesterEmail();
    }

    public function setRequesterEmailAttribute(?string $value): void
    {
        $this->attributes['requester_email'] = filled($value) ? mb_strtolower(trim($value)) : null;
    }

    /**
     * Whether the requester is known by email address only. Reads the column
     * and not the accessor: a ticket of another application, or one that came
     * back over the API, may lack the user as well and is no guest's.
     */
    public function isFromGuest(): bool
    {
        return $this->user_type === null && filled($this->attributes['requester_email'] ?? null);
    }

    /**
     * Whether a staff reply goes to the requester in a mail, with its text and
     * files, instead of a notice that there is one.
     */
    public function mailsReplies(): bool
    {
        return $this->isFromGuest()
            && (bool) $this->department()->withTrashed()->first()?->reply_text_in_mail;
    }

    /**
     * Whether a staff reply may take files. Not when it goes by mail from a
     * department that keeps files out of its mail.
     */
    public function repliesTakeFiles(): bool
    {
        $without = (array) config('help-desk.notifications.guest.departments_without_reply_files', []);

        return ! $this->mailsReplies()
            || ! in_array($this->department()->withTrashed()->first()?->slug, $without, true);
    }

    public function isFromGuestWithEmail(?string $email): bool
    {
        return $this->isFromGuest()
            && mb_strtolower(trim((string) $email)) === $this->attributes['requester_email'];
    }

    /**
     * Whether the requester wrote this comment. Comparing the author columns
     * is not enough: for a guest ticket and a system comment both are null.
     */
    public function isRequesterComment(TicketComment $comment): bool
    {
        if ($this->isFromGuest()) {
            return $comment->isFromGuest();
        }

        return $this->user_type !== null
            && $comment->author_type === $this->user_type
            && (string) $comment->author_id === (string) $this->user_id;
    }

    /**
     * The Message-IDs of the first and the latest mail from a guest, oldest
     * first, for the threading headers of a mail to them. Anything that is not
     * one well-formed id is left out, because it was written by the sender.
     *
     * @return list<string>
     */
    public function requesterMessageIds(): array
    {
        $latest = $this->comments()
            ->whereNull('author_type')
            ->where('author_email', $this->requesterEmail())
            ->whereNotNull('email_message_id')
            ->latest('id')
            ->value('email_message_id');

        $ids = array_map(
            fn (?string $id): string => '<'.trim((string) $id, " \t\n\r<>").'>',
            [$this->email_message_id, $latest],
        );

        return array_values(array_unique(array_filter(
            $ids,
            fn (string $id): bool => preg_match('/^<[\x21-\x3B\x3D\x3F-\x7E]+>$/D', $id) === 1,
        )));
    }

    /**
     * Notify the requester through their model, or by email alone when that
     * model belongs to another application sharing this help desk database.
     */
    public function notifyRequester(Notification $notification): void
    {
        $requester = $this->requester();

        if ($requester && method_exists($requester, 'notify')) {
            $requester->notify($notification);

            return;
        }

        if ($this->isFromGuest() && method_exists($notification, 'afterCommit')) {
            // The record of the mail must not be rolled back once it is sent.
            $notification->afterCommit();
        }

        if ($this->requester_email !== null) {
            NotificationFacade::route('mail', $this->requester_email)->notify($notification);
        }
    }

    /**
     * Build the action link of every help desk notification. The resolver
     * gets the ticket, the notifiable and whether the notifiable is an
     * operator (anyone other than the requester), so requesters and operators
     * can land on different panels. Register it in a service provider's boot().
     *
     * @param  (Closure(Ticket, object, bool): string)|null  $resolver
     */
    public static function resolveNotificationUrlUsing(?Closure $resolver): void
    {
        static::$notificationUrlResolver = $resolver;
    }

    /**
     * The link a notification about this ticket should point the notifiable
     * to, or the app home when no resolver is registered.
     */
    public function notificationUrl(object $notifiable): string
    {
        if (static::$notificationUrlResolver === null) {
            return url('/');
        }

        return (static::$notificationUrlResolver)($this, $notifiable, ! $this->isRequester($notifiable));
    }

    /**
     * Whether the notifiable is this ticket's requester. An on-demand mail
     * notifiable only ever reaches the requester (see notifyRequester()).
     */
    public function isRequester(object $notifiable): bool
    {
        if ($notifiable instanceof AnonymousNotifiable) {
            return true;
        }

        return $notifiable instanceof Model
            && $notifiable->getMorphClass() === $this->user_type
            && (string) $notifiable->getKey() === (string) $this->user_id;
    }

    /**
     * Whether the given user or operator may post a public reply. Requesters
     * are always allowed; when the department restricts replies to the owner,
     * only the currently assigned operator passes.
     */
    public function canBeAnsweredBy(Model $operator): bool
    {
        if ($this->isRequester($operator)) {
            return true;
        }

        // A deleted department still has the rules its tickets were opened under.
        $department = $this->department()->withTrashed()->first();

        if (! $department?->only_owner_replies) {
            return true;
        }

        return $this->assigned_to_id !== null
            && $this->assigned_to_type === $operator->getMorphClass()
            && (string) $this->assigned_to_id === (string) $operator->getKey();
    }

    /**
     * This ticket as it is in the database now, its row locked until the
     * surrounding transaction ends. Rules about who may do what are checked on
     * this copy: the instance at hand can be minutes old.
     *
     * @throws TicketNotFoundException when it is gone, or deleted
     */
    public function lockedCopy(): self
    {
        return $this->newQuery()->withoutGlobalScope('helpDeskApp')->lockForUpdate()->find($this->getKey())
            ?? throw TicketNotFoundException::withUuid((string) $this->uuid);
    }

    public function assignedTo(): MorphTo
    {
        return $this->morphTo('assignedTo');
    }

    /**
     * The assigned operator, or null when unassigned or their model is not
     * installed here.
     */
    public function resolvedAssignedTo(): ?Model
    {
        return $this->resolveMorphed('assignedTo', 'assigned_to_type');
    }

    /** @return MorphTo<Model, $this> */
    public function about(): MorphTo
    {
        return $this->morphTo('about');
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    /** @return BelongsTo<SlaPolicy, $this> */
    public function slaPolicy(): BelongsTo
    {
        return $this->belongsTo(SlaPolicy::class, 'sla_policy_id');
    }

    /**
     * Run the callback in a transaction on the connection of this ticket. When
     * it fails, this instance does not keep changes the database does not have:
     * saving them again would then find nothing to save.
     *
     * @internal
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function runInTransaction(Closure $callback): mixed
    {
        $state = get_object_vars($this);
        $unsaved = $this->getDirty();
        $finished = false;
        $storedFiles = StoredFiles::open($this->getConnection());

        try {
            $result = $this->getConnection()->transaction(function () use ($callback, &$finished) {
                $result = $callback();
                $finished = true;

                return $result;
            });
        } catch (Throwable $exception) {
            if ($finished) {
                // The commit failed, or a listener that waited for it did:
                // only the database knows which.
                $this->restoreFromDatabase($state, $unsaved);
            } else {
                $this->restoreState($state);
            }

            $storedFiles->deleteOrphans();

            throw $exception;
        }

        $storedFiles->keep();

        return $result;
    }

    /** @param  array<string, mixed>  $state */
    protected function restoreState(array $state): void
    {
        foreach ($state as $property => $value) {
            $this->{$property} = $value;
        }
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $unsaved
     */
    protected function restoreFromDatabase(array $state, array $unsaved): void
    {
        try {
            $this->refreshKeeping($unsaved, $state['original']);
        } catch (ModelNotFoundException) {
            // A new ticket that was not committed.
            $this->restoreState($state);
        } catch (Throwable) {
            // The database cannot tell. The caller gets the first exception.
        }

        $this->changes = $state['changes'];
    }

    /**
     * Refresh, and keep the unsaved values the database still has not got.
     *
     * @param  array<string, mixed>  $unsaved
     * @param  array<string, mixed>  $original
     */
    protected function refreshKeeping(array $unsaved, array $original): void
    {
        // Not refresh(): when a relation cannot be loaded again, that leaves
        // the new values as the original ones.
        $stored = $this->newQueryWithoutScopes()->useWritePdo()->findOrFail($this->getKey());
        $this->setRawAttributes($stored->getAttributes(), true);

        foreach ($unsaved as $key => $value) {
            $current = $this->attributes[$key] ?? null;
            $this->attributes[$key] = $original[$key] ?? null;
            $this->attributes[$key] = $this->originalIsEquivalent($key) ? $value : $current;
        }

        $this->load(array_keys($this->relations));
    }

    /** @return HasMany<TicketComment, $this> */
    public function comments(): HasMany
    {
        return $this->hasMany(TicketComment::class, 'ticket_id');
    }

    /** @return HasMany<TicketAttachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(TicketAttachment::class, 'ticket_id');
    }

    /**
     * What the requester may see: the files of the ticket itself and those of
     * public comments, never those of a private note.
     *
     * @return HasMany<TicketAttachment, $this>
     */
    public function publicAttachments(): HasMany
    {
        return $this->attachments()->where(fn (Builder $query) => $query
            ->whereNull('comment_id')
            ->orWhereIn('comment_id', $this->comments()->public()->select('id')));
    }

    /** @return HasMany<TicketHistory, $this> */
    public function history(): HasMany
    {
        return $this->hasMany(TicketHistory::class, 'ticket_id');
    }

    /** @return HasMany<TicketWatcher, $this> */
    public function watchers(): HasMany
    {
        return $this->hasMany(TicketWatcher::class, 'ticket_id');
    }

    /** @return HasOne<TicketFeedback, $this> */
    public function feedback(): HasOne
    {
        return $this->hasOne(TicketFeedback::class, 'ticket_id');
    }

    /**
     * The label of the application the ticket came from, falling back to its
     * key so the column is never blank for a ticket that has one.
     */
    protected function appName(): Attribute
    {
        return Attribute::get(function (): ?string {
            $name = data_get($this->metadata, 'app.name');

            return filled($name) ? (string) $name : $this->app_key;
        });
    }

    /**
     * The company's label as given when the ticket was created, falling back
     * to its id — tickets created before the label was stored have only that.
     */
    protected function companyName(): Attribute
    {
        return Attribute::get(function (): ?string {
            $name = data_get($this->metadata, 'company.name');

            return filled($name) ? (string) $name : $this->company_id;
        });
    }

    /** @param Builder<static> $query */
    public function scopeForApp(Builder $query, ?string $key): Builder
    {
        return $key === null
            ? $query->whereNull('app_key')
            : $query->where('app_key', $key);
    }

    /**
     * Tickets raised by one company in a multi-company installation. The
     * value is supplied by the caller when creating a ticket — the package
     * has no notion of what a "company" is, only that tickets may carry one.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeForCompany(Builder $query, ?string $companyId): Builder
    {
        return $companyId === null
            ? $query->whereNull('company_id')
            : $query->where('company_id', $companyId);
    }

    /**
     * Tickets attached to a specific record of the application.
     *
     * Both columns are always matched, and the key is cast to string so
     * integer ids, UUIDs and ULIDs all compare safely against `about_id`.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeAbout(Builder $query, Model $record): Builder
    {
        $table = $query->getModel()->getTable();

        return $query
            ->where("{$table}.about_type", $record->getMorphClass())
            ->where("{$table}.about_id", (string) $record->getKey());
    }

    /** @param Builder<static> $query */
    public function scopeByStatus(Builder $query, TicketStatus $status): Builder
    {
        return $query->where('status', $status);
    }

    /** @param Builder<static> $query */
    public function scopeByPriority(Builder $query, TicketPriority $priority): Builder
    {
        return $query->where('priority', $priority);
    }

    /**
     * The statuses a list is narrowed to, as strings, enums or a mix of both.
     *
     * An unknown value throws rather than quietly matching nothing: a list
     * that came back empty because of a typo looks exactly like a list that
     * came back empty because there is nothing to show.
     *
     * @param  array<int, TicketStatus|string>|TicketStatus|string|null  $status
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeStatusIn(Builder $query, array|TicketStatus|string|null $status): Builder
    {
        $values = self::statusValues($status);

        return $values === [] ? $query : $query->whereIn('status', $values);
    }

    /**
     * @param  array<int, TicketPriority|string>|TicketPriority|string|null  $priority
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopePriorityIn(Builder $query, array|TicketPriority|string|null $priority): Builder
    {
        $values = self::priorityValues($priority);

        return $values === [] ? $query : $query->whereIn('priority', $values);
    }

    /**
     * Title and reference number only.
     *
     * Not the description: it arrives as rich text, and matching the markup
     * would produce hits the user cannot see anywhere in the row.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        if (! filled($term)) {
            return $query;
        }

        // `!` rather than the usual backslash: the escape character has to be
        // written into the SQL, and a backslash literal is spelled differently
        // on MySQL than on SQLite and Postgres. LOWER() because LIKE is
        // case-sensitive on Postgres and a search box that is not on one
        // database and is on another is worse than either.
        $term = '%'.mb_strtolower(str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term)).'%';

        return $query->where(fn (Builder $query) => $query
            ->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$term])
            ->orWhereRaw("LOWER(reference_number) LIKE ? ESCAPE '!'", [$term]));
    }

    /**
     * Newest first unless told otherwise, so the default list is unchanged.
     *
     * `priority` and `status` are stored as their string values, so ordering
     * by the column alphabetically would put `high` above `low` and call it
     * sorted. Both are ordered by the enum's own sequence instead — severity
     * for priority, lifecycle for status.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeSorted(Builder $query, ?string $sort = null, string $direction = 'desc'): Builder
    {
        self::assertSortable($sort, $direction);

        if ($sort === null) {
            return $query->latest();
        }

        return match ($sort) {
            'priority' => $query->orderByRaw(self::enumOrder('priority', TicketPriority::cases()).' '.$direction),
            'status' => $query->orderByRaw(self::enumOrder('status', TicketStatus::cases()).' '.$direction),
            default => $query->orderBy($sort, $direction),
        };
    }

    /**
     * A caller-supplied column reaches the query builder, so this is an
     * allow-list on principle, not because of what is in the table today.
     *
     * Shared with the API driver, which checks before spending a round trip on
     * a sort the central application would refuse anyway.
     */
    public static function assertSortable(?string $sort, string $direction = 'desc'): void
    {
        if (! in_array($direction, ['asc', 'desc'], true)) {
            throw new InvalidArgumentException("Sort direction [{$direction}] is not asc or desc.");
        }

        if ($sort !== null && ! in_array($sort, self::SORTABLE, true)) {
            throw new InvalidArgumentException(
                "Tickets cannot be sorted by [{$sort}]. Sortable: ".implode(', ', self::SORTABLE).'.'
            );
        }
    }

    /**
     * @param  array<int, TicketStatus|string>|TicketStatus|string|null  $status
     * @return list<string>
     */
    public static function statusValues(array|TicketStatus|string|null $status): array
    {
        return array_values(array_map(
            fn (TicketStatus|string $value): string => $value instanceof TicketStatus
                ? $value->value
                : (TicketStatus::tryFrom($value) ?? throw new InvalidArgumentException("Unknown ticket status [{$value}]."))->value,
            Arr::wrap($status),
        ));
    }

    /**
     * @param  array<int, TicketPriority|string>|TicketPriority|string|null  $priority
     * @return list<string>
     */
    public static function priorityValues(array|TicketPriority|string|null $priority): array
    {
        return array_values(array_map(
            fn (TicketPriority|string $value): string => $value instanceof TicketPriority
                ? $value->value
                : (TicketPriority::tryFrom($value) ?? throw new InvalidArgumentException("Unknown ticket priority [{$value}]."))->value,
            Arr::wrap($priority),
        ));
    }

    /**
     * @param  array<int, TicketPriority|TicketStatus>  $cases
     */
    protected static function enumOrder(string $column, array $cases): string
    {
        $whens = '';

        foreach ($cases as $index => $case) {
            $whens .= " WHEN '{$case->value}' THEN {$index}";
        }

        return "CASE {$column}{$whens} END";
    }

    /** @param Builder<static> $query */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNotIn('status', [
            TicketStatus::Closed->value,
            TicketStatus::Resolved->value,
        ]);
    }

    /** @param Builder<static> $query */
    public function scopeClosed(Builder $query): Builder
    {
        return $query->whereIn('status', [
            TicketStatus::Closed->value,
            TicketStatus::Resolved->value,
        ]);
    }

    /** @param Builder<static> $query */
    public function scopeOverdue(Builder $query): Builder
    {
        return $query->whereNotNull('due_at')
            ->where('due_at', '<', now())
            ->whereNotIn('status', [
                TicketStatus::Closed->value,
                TicketStatus::Resolved->value,
            ]);
    }

    /** @param Builder<static> $query */
    public function scopeUnassigned(Builder $query): Builder
    {
        return $query->whereNull('assigned_to_id');
    }

    /**
     * Tickets with at least one unseen public reply from someone other than
     * the requester (a comment without an author counts as not the requester's).
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeWithUnseenReplies(Builder $query): Builder
    {
        $ticketsTable = $this->getTable();
        $commentsTable = $this->comments()->getRelated()->getTable();

        return $query->whereHas('comments', function (Builder $comments) use ($ticketsTable, $commentsTable): void {
            $comments->where("{$commentsTable}.is_internal", false)
                ->where("{$commentsTable}.type", CommentType::Reply)
                ->where(function (Builder $author) use ($ticketsTable, $commentsTable): void {
                    $author->whereNull("{$commentsTable}.author_type")
                        ->orWhereNull("{$commentsTable}.author_id")
                        ->orWhereNull("{$ticketsTable}.user_type")
                        ->orWhereNull("{$ticketsTable}.user_id")
                        ->orWhereColumn("{$commentsTable}.author_type", '!=', "{$ticketsTable}.user_type")
                        ->orWhereColumn("{$commentsTable}.author_id", '!=', "{$ticketsTable}.user_id");
                })
                // On a ticket of a guest, a comment that carries an address is their own.
                ->where(fn (Builder $guest) => $guest
                    ->whereNotNull("{$ticketsTable}.user_id")
                    ->orWhereNull("{$commentsTable}.author_email"))
                ->where(function (Builder $seen) use ($ticketsTable, $commentsTable): void {
                    $seen->whereNull("{$ticketsTable}.requester_seen_comment_id")
                        ->orWhereColumn("{$commentsTable}.id", '>', "{$ticketsTable}.requester_seen_comment_id");
                });
        });
    }

    /**
     * Whether this ticket has a public reply from someone other than the
     * requester with an id above the requester's seen marker.
     */
    public function hasUnseenReply(): bool
    {
        $userType = $this->getAttribute('user_type');
        $userId = $this->getAttribute('user_id');

        return $this->comments()
            ->public()
            ->replies()
            ->when(
                $userType !== null && $userId !== null,
                fn (Builder $query) => $query->where(function (Builder $author) use ($userType, $userId): void {
                    $author->whereNull('author_type')
                        ->orWhereNull('author_id')
                        ->orWhere('author_type', '!=', $userType)
                        ->orWhere('author_id', '!=', $userId);
                }),
            )
            ->when($this->isFromGuest(), fn (Builder $query) => $query->whereNull('author_email'))
            ->when(
                $this->requester_seen_comment_id !== null,
                fn (Builder $query) => $query->where('id', '>', $this->requester_seen_comment_id),
            )
            ->exists();
    }

    /**
     * Advance the requester's seen marker atomically. Never moves backwards,
     * even when called on a stale instance loaded before a newer mark.
     */
    public function markSeenByRequester(?TicketComment $last = null): void
    {
        if ($last !== null && (int) $last->ticket_id !== (int) $this->getKey()) {
            throw new InvalidArgumentException('Comment does not belong to this ticket.');
        }

        $targetId = $last !== null
            ? $last->getKey()
            : $this->comments()
                ->public()
                ->replies()
                ->max('id');

        if ($targetId === null) {
            return;
        }

        $targetId = (int) $targetId;
        $now = now();

        // Past Eloquent, which would move updated_at: reading a ticket is no
        // activity on it, and closing stale tickets goes by that column.
        $updated = static::withTrashed()
            ->toBase()
            ->where($this->getKeyName(), $this->getKey())
            ->where(function (QueryBuilder $query) use ($targetId): void {
                $query->whereNull('requester_seen_comment_id')
                    ->orWhere('requester_seen_comment_id', '<', $targetId);
            })
            ->update([
                'requester_seen_comment_id' => $targetId,
                'requester_seen_at' => $now,
            ]);

        if ($updated > 0) {
            $this->requester_seen_comment_id = $targetId;
            $this->requester_seen_at = $now;
            $this->syncOriginalAttributes(['requester_seen_comment_id', 'requester_seen_at']);
        }
    }

    public function isOpen(): bool
    {
        return ! in_array($this->status, [TicketStatus::Closed, TicketStatus::Resolved]);
    }

    public function isClosed(): bool
    {
        return $this->status === TicketStatus::Closed;
    }

    public function isResolved(): bool
    {
        return $this->status === TicketStatus::Resolved;
    }

    public function isAssigned(): bool
    {
        return $this->assigned_to_id !== null;
    }

    public function isOverdue(): bool
    {
        return $this->due_at !== null && $this->due_at->isPast() && $this->isOpen();
    }

    /**
     * Whether a requester may still submit CSAT feedback: the ticket has
     * reached a terminal-enough state (closed or resolved), nobody has
     * submitted feedback for it yet, and the configured window since it got
     * there has not elapsed.
     */
    public function canReceiveFeedback(): bool
    {
        if (! $this->isClosed() && ! $this->isResolved()) {
            return false;
        }

        if ($this->feedback !== null) {
            return false;
        }

        $since = $this->closed_at ?? $this->updated_at;

        if ($since === null) {
            return false;
        }

        $windowDays = config('help-desk.feedback.window_days', 14);

        return $since->copy()->addDays($windowDays)->isFuture();
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
