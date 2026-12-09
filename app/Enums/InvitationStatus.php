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

    public function label(): string
    {
        return match ($this) {
            self::NotResponded => 'No response',
            self::Partial => 'Partly responded',
            self::Complete => 'Responded',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::NotResponded => 'zinc',
            self::Partial => 'amber',
            self::Complete => 'lime',
        };
    }
}
