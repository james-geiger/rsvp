<?php

namespace App\Enums;

enum EventAccess: string
{
    /** Only people the host invited can reply. */
    case InviteOnly = 'invite_only';

    /** Anyone with the shared link can reply, without an invitation. */
    case Open = 'open';

    public function label(): string
    {
        return match ($this) {
            self::InviteOnly => 'Invite only',
            self::Open => 'Open to anyone',
        };
    }
}
