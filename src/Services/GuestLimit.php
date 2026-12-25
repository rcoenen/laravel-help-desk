<?php

namespace JeffersonGoncalves\HelpDesk\Services;

use JeffersonGoncalves\HelpDesk\Models\Department;
use JeffersonGoncalves\HelpDesk\Models\Ticket;

class GuestLimit
{
    /**
     * Whether this address has opened as many tickets in the department today
     * as `daily_guest_limit` allows. Deleted tickets count too, or deleting
     * them would let the next ones in.
     *
     * Only an answer: what happens to a mail over the limit is the caller's
     * decision. Ask it in the transaction that opens the ticket: the department
     * stays locked until that ends, so two mails are never counted at once.
     */
    public function reached(Department $department, string $email): bool
    {
        if ($department->daily_guest_limit === null) {
            return false;
        }

        $locked = Department::withTrashed()->lockForUpdate()->find($department->getKey());
        $limit = ($locked ?? $department)->daily_guest_limit;

        if ($limit === null) {
            return false;
        }

        // A locking read also sees what was saved after this transaction began.
        // It fetches the ids because PostgreSQL locks no rows for a COUNT.
        $ids = Ticket::withTrashed()
            ->where('department_id', $department->getKey())
            ->whereNull('user_type')
            ->where('requester_email', mb_strtolower(trim($email)))
            ->where('created_at', '>=', now()->startOfDay())
            ->sharedLock()
            ->pluck('id')
            ->all();

        return count($ids) >= $limit;
    }
}
