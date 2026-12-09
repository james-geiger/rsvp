<?php

namespace App\Enums;

enum DeliveryKind: string
{
    case Invitation = 'invitation';
    case Reminder = 'reminder';
}
