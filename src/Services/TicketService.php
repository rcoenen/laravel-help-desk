<?php

namespace JeffersonGoncalves\HelpDesk\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JeffersonGoncalves\HelpDesk\Contracts\TicketRepository;
use JeffersonGoncalves\HelpDesk\Enums\HistoryAction;
use JeffersonGoncalves\HelpDesk\Enums\TicketPriority;
use JeffersonGoncalves\HelpDesk\Enums\TicketStatus;
use JeffersonGoncalves\HelpDesk\Events\TicketAssigned;
use JeffersonGoncalves\HelpDesk\Events\TicketClosed;
use JeffersonGoncalves\HelpDesk\Events\TicketCreated;
use JeffersonGoncalves\HelpDesk\Events\TicketDeleted;
use JeffersonGoncalves\HelpDesk\Events\TicketPriorityChanged;
use JeffersonGoncalves\HelpDesk\Events\TicketReopened;
use JeffersonGoncalves\HelpDesk\Events\TicketStatusChanged;
use JeffersonGoncalves\HelpDesk\Events\TicketUpdated;
use JeffersonGoncalves\HelpDesk\Exceptions\InvalidStatusTransitionException;
use JeffersonGoncalves\HelpDesk\Exceptions\TicketNotFoundException;
use JeffersonGoncalves\HelpDesk\Exceptions\UnauthorizedOperatorException;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketHistory;
use JeffersonGoncalves\HelpDesk\Models\TicketWatcher;

class TicketService implements TicketRepository
{
    public function create(array $data, Model $user): Ticket
    {
        return $this->open($data, Ticket::snapshotOf($user), [
            'user_type' => $user->getMorphClass(),
            'user_id' => $user->getKey(),
            'requester_email' => null,
            'requester_name' => null,
        ]);
    }

    /**
     * A ticket for someone known by email address only. No account is looked
     * up, also when the address belongs to one: an address is no proof of who
     * is writing.
     *
     * @param  array<string, mixed>  $data
     */
    public function createForGuest(array $data, string $email, ?string $name = null): Ticket
    {
        if (! filled($email)) {
            throw new InvalidArgumentException('A guest ticket needs an email address.');
        }

        $name = filled($name) ? Str::limit(trim($name), 255, '') : null;

        return $this->open($data, array_filter(['name' => $name, 'email' => mb_strtolower(trim($email))]), [
            'user_type' => null,
            'user_id' => null,
            'requester_email' => $email,
            'requester_name' => $name,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $requester
     */
    protected function open(array $data, array $snapshot, array $requester): Ticket
    {
        $hasAbout = array_key_exists('about', $data);
        $about = $data['about'] ?? null;
        unset($data['about']);

        if ($hasAbout && $about !== null && ! $about instanceof Model) {
            throw new InvalidArgumentException('The [about] value must be an Eloquent model or null.');
        }

        return DB::transaction(function () use ($data, $snapshot, $requester, $hasAbout, $about) {
            // Not a column: the package has no companies table, so the label
            // travels in metadata the way the requester's name does.
            $companyName = $data['company_name'] ?? null;
            unset($data['company_name']);

            $ticket = new Ticket;
            $ticket->fill($data);
            $ticket->fill($requester);

            if ($hasAbout) {
                $ticket->about_type = $about?->getMorphClass();
                $ticket->about_id = $about !== null ? (string) $about->getKey() : null;
            }

            // Copied, not joined: another application sharing this database
            // cannot load the requester, and a later rename or delete must not
            // rewrite who opened the ticket.
            $ticket->metadata = array_merge($ticket->metadata ?? [], [
                'requester' => $snapshot,
            ], filled($companyName) ? ['company' => ['name' => (string) $companyName]] : []);

            if (! isset($data['source'])) {
                $ticket->source = 'web';
            }

            $ticket->save();
            $ticket->load(['department', 'category']);

            event(new TicketCreated($ticket));

            return $ticket;
        });
    }

    public function update(Ticket $ticket, array $data, ?Model $performer = null): Ticket
    {
        return DB::transaction(function () use ($ticket, $data, $performer) {
            if (isset($data['status'])) {
                $newStatus = $data['status'] instanceof TicketStatus
                    ? $data['status']
                    : TicketStatus::from($data['status']);

                if ($newStatus !== $ticket->status && ! $ticket->status->canTransitionTo($newStatus)) {
                    throw InvalidStatusTransitionException::make($ticket->status, $newStatus);
                }
            }

            $oldStatus = $ticket->status;
            $oldPriority = $ticket->priority;

            $ticket->fill($data);
            $changes = $ticket->getDirty();
            $ticket->save();

            if (isset($changes['status']) && $oldStatus !== $ticket->status) {
                event(new TicketStatusChanged($ticket, $oldStatus, $ticket->status, $performer));

                if ($ticket->status === TicketStatus::Closed) {
                    $ticket->update(['closed_at' => now()]);
                    event(new TicketClosed($ticket, $performer));
                }

                if ($oldStatus === TicketStatus::Closed && $ticket->status === TicketStatus::Open) {
                    $ticket->update(['closed_at' => null]);
                    event(new TicketReopened($ticket, $performer));
                }
            }

            if (isset($changes['priority']) && $oldPriority !== $ticket->priority) {
                event(new TicketPriorityChanged($ticket, $oldPriority, $ticket->priority, $performer));
            }

            event(new TicketUpdated($ticket, $changes, $performer));

            return $ticket->refresh();
        });
    }

    public function changeStatus(Ticket $ticket, TicketStatus $newStatus, ?Model $performer = null): Ticket
    {
        $oldStatus = $ticket->status;

        if (! $oldStatus->canTransitionTo($newStatus)) {
            throw InvalidStatusTransitionException::make($oldStatus, $newStatus);
        }

        return $this->update($ticket, ['status' => $newStatus], $performer);
    }

    public function assign(Ticket $ticket, Model $operator, ?Model $assignedBy = null): Ticket
    {
        $ticket->assigned_to_type = $operator->getMorphClass();
        $ticket->assigned_to_id = $operator->getKey();
        $ticket->save();

        event(new TicketAssigned($ticket, $operator, $assignedBy));

        return $ticket;
    }

    /**
     * Claim an unassigned ticket. Returns false when someone else already
     * holds it, without firing events or touching history. The row is locked
     * and saved through the model, so of two that claim it only the first
     * gets it, and an application's own rules on saving a ticket still run.
     */
    public function take(Ticket $ticket, Model $operator): bool
    {
        $taken = $ticket->getConnection()->transaction(function () use ($ticket, $operator): bool {
            $current = Ticket::query()->lockForUpdate()->find($ticket->getKey());

            if ($current === null || $current->assigned_to_id !== null) {
                return false;
            }

            $this->saveOwner($current, $operator);

            return true;
        });

        if ($taken) {
            $this->syncOwner($ticket, $operator);

            event(new TicketAssigned($ticket, $operator, $operator));
        }

        return $taken;
    }

    protected function saveOwner(Ticket $ticket, Model $operator): void
    {
        $ticket->assigned_to_type = $operator->getMorphClass();
        $ticket->assigned_to_id = $operator->getKey();

        // A listener on the model can refuse without an exception.
        if (! $ticket->save()) {
            throw UnauthorizedOperatorException::refused($ticket->id);
        }
    }

    /** Brings the caller's own instance in line with the row just saved. */
    protected function syncOwner(Ticket $ticket, Model $operator): void
    {
        $ticket->assigned_to_type = $operator->getMorphClass();
        $ticket->assigned_to_id = $operator->getKey();
        $ticket->syncOriginalAttributes(['assigned_to_type', 'assigned_to_id']);
        $ticket->unsetRelation('assignedTo');
    }

    /**
     * Reassign a ticket to the given operator, recording both the previous
     * owner and the new one in the ticket history.
     */
    public function takeOver(Ticket $ticket, Model $operator): void
    {
        $ticket->getConnection()->transaction(function () use ($ticket, $operator): void {
            $current = Ticket::query()->lockForUpdate()->findOrFail($ticket->getKey());

            $previousType = $current->assigned_to_type;
            $previousId = $current->assigned_to_id;
            $operatorType = $operator->getMorphClass();
            $operatorId = $operator->getKey();

            if ($previousType === $operatorType && (string) $previousId === (string) $operatorId) {
                return;
            }

            $previousOwner = $current->resolvedAssignedTo();

            $this->saveOwner($current, $operator);
            $this->syncOwner($ticket, $operator);

            $operatorName = $operator->getAttribute('name') ?? "#{$operatorId}";
            $previousName = $previousOwner?->getAttribute('name') ?? ($previousId !== null ? "#{$previousId}" : null);

            $description = $previousId !== null
                ? "Ticket taken over from {$previousName} by {$operatorName}."
                : "Ticket taken by {$operatorName}.";

            TicketHistory::create([
                'ticket_id' => $current->id,
                'performer_type' => $operatorType,
                'performer_id' => $operatorId,
                'action' => HistoryAction::Assigned,
                'field' => 'assigned_to',
                'old_value' => $previousId !== null ? (string) $previousId : null,
                'new_value' => (string) $operatorId,
                'description' => $description,
                'metadata' => array_filter([
                    'performer' => TicketHistory::snapshotOf($operator),
                    'previous_assigned_to_type' => $previousType,
                    'previous_assigned_to_id' => $previousId,
                    'previous_assignee' => $previousOwner ? TicketHistory::snapshotOf($previousOwner) : null,
                    'taken_over' => true,
                ], fn ($value) => $value !== null),
            ]);
        });
    }

    public function unassign(Ticket $ticket, ?Model $performer = null): Ticket
    {
        $ticket->assigned_to_type = null;
        $ticket->assigned_to_id = null;
        $ticket->save();

        event(new TicketUpdated($ticket, ['assigned_to_id' => null], $performer));

        return $ticket;
    }

    public function close(Ticket $ticket, ?Model $performer = null): Ticket
    {
        return $this->changeStatus($ticket, TicketStatus::Closed, $performer);
    }

    public function reopen(Ticket $ticket, ?Model $performer = null): Ticket
    {
        return $this->changeStatus($ticket, TicketStatus::Open, $performer);
    }

    public function delete(Ticket $ticket, ?Model $performer = null): bool
    {
        event(new TicketDeleted($ticket, $performer));

        return $ticket->delete();
    }

    public function findByUuid(string $uuid): Ticket
    {
        // Postgres's native uuid column rejects a malformed literal with a raw
        // SQL error instead of just finding no rows, so validate the format first.
        $ticket = Str::isUuid($uuid) ? Ticket::where('uuid', $uuid)->first() : null;

        if (! $ticket) {
            throw TicketNotFoundException::withUuid($uuid);
        }

        return $ticket;
    }

    public function findByReference(string $reference): Ticket
    {
        $ticket = Ticket::where('reference_number', $reference)->first();

        if (! $ticket) {
            throw TicketNotFoundException::withReference($reference);
        }

        return $ticket;
    }

    /**
     * @param  array<int, TicketStatus|string>|TicketStatus|string|null  $status
     * @param  array<int, TicketPriority|string>|TicketPriority|string|null  $priority
     * @return LengthAwarePaginator<int, Ticket>
     */
    public function forActor(
        Model $user,
        int $perPage = 25,
        int $page = 1,
        array|TicketStatus|string|null $status = null,
        array|TicketPriority|string|null $priority = null,
        ?string $search = null,
        ?string $sort = null,
        string $direction = 'desc',
    ): LengthAwarePaginator {
        // Both conditions, always. The type alone would match another model
        // class's row with the same key; the key alone would match another
        // user entirely. This mirrors what the API scopes server-side, except
        // here nothing else enforces it.
        //
        // The filters go on after them, so none of them can widen the scope.
        return Ticket::query()
            ->where('user_type', $user->getMorphClass())
            ->where('user_id', $user->getKey())
            ->statusIn($status)
            ->priorityIn($priority)
            ->search($search)
            ->sorted($sort, $direction)
            ->paginate(perPage: $perPage, page: $page);
    }

    public function addWatcher(Ticket $ticket, Model $watcher): void
    {
        $ticket->watchers()->firstOrCreate([
            'watcher_type' => $watcher->getMorphClass(),
            'watcher_id' => $watcher->getKey(),
        ], [
            'metadata' => ['watcher' => TicketWatcher::snapshotOf($watcher)],
        ]);
    }

    public function removeWatcher(Ticket $ticket, Model $watcher): void
    {
        $ticket->watchers()
            ->where('watcher_type', $watcher->getMorphClass())
            ->where('watcher_id', $watcher->getKey())
            ->delete();
    }
}
