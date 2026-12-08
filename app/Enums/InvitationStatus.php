<?php

namespace App\Enums;

/**
 * Derived from the statuses of an invitation's named guests.
 */
enum InvitationStatus: string
{
    case NotResponded = 'not_responded';
    case Partial = 'partial';
    case Complete = 'complete';
}
