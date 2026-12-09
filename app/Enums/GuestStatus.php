<?php

namespace App\Enums;

enum GuestStatus: string
{
    case Pending = 'pending';
    case Attending = 'attending';
    case Maybe = 'maybe';
    case Declined = 'declined';

    /**
     * The label used when an event has not customised this status.
     */
    public function defaultLabel(): string
    {
        return match ($this) {
            self::Pending => 'No response',
            self::Attending => 'Going',
            self::Maybe => 'Maybe',
            self::Declined => "Can't go",
        };
    }

    /**
     * Flux badge colour.
     */
    public function color(): string
    {
        return match ($this) {
            self::Pending => 'zinc',
            self::Attending => 'lime',
            self::Maybe => 'amber',
            self::Declined => 'rose',
        };
    }

    /**
     * Statuses a host may offer to guests as response options.
     *
     * @return list<self>
     */
    public static function offerable(): array
    {
        return [self::Attending, self::Maybe, self::Declined];
    }
}
