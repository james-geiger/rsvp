<?php

namespace App\Rules;

use App\Support\PhoneNumber as Phone;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class PhoneNumber implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (filled($value) && Phone::normalize(is_string($value) ? $value : null) === null) {
            $fail('Enter a valid phone number, including the country code if it\'s outside '.config('rsvp.phone_region').'.');
        }
    }
}
