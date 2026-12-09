<?php

namespace App\Enums;

enum DeliveryChannel: string
{
    case Email = 'email';
    case Sms = 'sms';

    public function label(): string
    {
        return match ($this) {
            self::Email => 'email',
            self::Sms => 'text',
        };
    }
}
