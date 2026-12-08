<?php

namespace App\Enums;

enum EventState: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Cancelled = 'cancelled';

    public function isVisibleToGuests(): bool
    {
        return $this !== self::Draft;
    }

    public function acceptsResponses(): bool
    {
        return $this === self::Published;
    }
}
