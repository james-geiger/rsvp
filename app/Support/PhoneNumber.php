<?php

namespace App\Support;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/**
 * Phone numbers are stored in E.164 (+15551234567), the form Twilio needs.
 */
class PhoneNumber
{
    /**
     * The E.164 form of a number typed any common way, or null if it isn't a valid number.
     * Numbers without a country code are read as config('rsvp.phone_region').
     */
    public static function normalize(?string $input, ?string $region = null): ?string
    {
        $input = trim((string) $input);

        if ($input === '') {
            return null;
        }

        $util = PhoneNumberUtil::getInstance();

        try {
            $number = $util->parse($input, $region ?? config('rsvp.phone_region'));
        } catch (NumberParseException) {
            return null;
        }

        return $util->isValidNumber($number) ? $util->format($number, PhoneNumberFormat::E164) : null;
    }

    /**
     * A stored number formatted for people: national style at home, international otherwise.
     */
    public static function display(?string $e164): ?string
    {
        if ($e164 === null || $e164 === '') {
            return null;
        }

        $util = PhoneNumberUtil::getInstance();

        try {
            $number = $util->parse($e164);
        } catch (NumberParseException) {
            return $e164;
        }

        $home = $util->getRegionCodeForNumber($number) === config('rsvp.phone_region');

        return $util->format($number, $home ? PhoneNumberFormat::NATIONAL : PhoneNumberFormat::INTERNATIONAL);
    }
}
