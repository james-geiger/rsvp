<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Incoming texts from Twilio. Only opt-out keywords matter: STOP stops texts to that number
 * (for every host), START allows them again. Twilio itself also blocks sends to numbers
 * that replied STOP; this keeps the app's records in step so hosts can see it.
 */
class TwilioWebhookController extends Controller
{
    private const STOP = ['STOP', 'STOPALL', 'UNSUBSCRIBE', 'CANCEL', 'END', 'QUIT', 'OPTOUT', 'REVOKE'];

    private const START = ['START', 'UNSTOP', 'YES', 'OPTIN'];

    public function __invoke(Request $request): Response
    {
        abort_unless($this->signatureIsValid($request), 403);

        $phone = PhoneNumber::normalize((string) $request->input('From'));
        $keyword = strtoupper((string) ($request->input('OptOutType') ?: trim((string) $request->input('Body'))));

        if ($phone !== null && in_array($keyword, self::STOP, true)) {
            Contact::where('phone', $phone)->whereNull('sms_opted_out_at')->update(['sms_opted_out_at' => now()]);
        } elseif ($phone !== null && in_array($keyword, self::START, true)) {
            Contact::where('phone', $phone)->update(['sms_opted_out_at' => null]);
        }

        return response('<?xml version="1.0" encoding="UTF-8"?><Response/>', 200, ['Content-Type' => 'text/xml']);
    }

    /**
     * Twilio signs the full URL followed by each POST field (sorted by name) with the auth
     * token: https://www.twilio.com/docs/usage/security#validating-requests
     */
    private function signatureIsValid(Request $request): bool
    {
        $token = config('services.twilio.token');
        $signature = (string) $request->header('X-Twilio-Signature');

        if (blank($token) || $signature === '') {
            return false;
        }

        $params = $request->post();
        ksort($params);

        $payload = $request->fullUrl();

        foreach ($params as $key => $value) {
            $payload .= $key.(is_array($value) ? implode('', $value) : $value);
        }

        return hash_equals(base64_encode(hash_hmac('sha1', $payload, (string) $token, true)), $signature);
    }
}
