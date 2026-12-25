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
     * decision.
     */
    public function reached(Department $department, string $email): bool
    {
        if ($department->daily_guest_limit === null) {
            return false;
        }

        return Ticket::withTrashed()
            ->where('department_id', $department->getKey())
            ->whereNull('user_type')
            ->where('requester_email', mb_strtolower(trim($email)))
            ->where('created_at', '>=', now()->startOfDay())
            ->count() >= $department->daily_guest_limit;
    }
}
