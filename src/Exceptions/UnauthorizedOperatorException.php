<?php

namespace JeffersonGoncalves\HelpDesk\Exceptions;

use RuntimeException;

class UnauthorizedOperatorException extends RuntimeException
{
    public static function forDepartment(int $departmentId): self
    {
        return new self("Operator is not authorized for department [{$departmentId}].");
    }

    public static function forTicket(int $ticketId): self
    {
        return new self("Operator is not authorized to manage ticket [{$ticketId}].");
    }

    public static function notOwner(int $ticketId): self
    {
        return new self("Only the assigned operator may reply to ticket [{$ticketId}].");
    }

    public static function refused(int $ticketId): self
    {
        return new self("Ticket [{$ticketId}] cannot be assigned to this operator.");
    }
}
