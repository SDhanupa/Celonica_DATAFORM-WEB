<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Exception;

class SmsService
{
    protected $username;
    protected $password;
    protected $senderId;

    public function __construct()
    {
        $this->username = config('services.textware.username');
        $this->password = config('services.textware.password');
        $this->senderId = config('services.textware.sender_id');
    }

    /**
     * Sri Lankan mobile number in the gateway's format: 94 + 9 digits (e.g. 94771234567).
     * Accepts what people type: 0771234567, 077 123 4567, +94 77 123 4567, 0094771234567, 771234567.
     * Returns null when it is not a Sri Lankan mobile number.
     */
    public static function normalizeMobile(?string $mobile): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $mobile);
        if (str_starts_with($digits, '0094')) $digits = substr($digits, 2);
        if (strlen($digits) === 10 && str_starts_with($digits, '0')) $digits = '94' . substr($digits, 1);
        if (strlen($digits) === 9 && str_starts_with($digits, '7')) $digits = '94' . $digits;
        return preg_match('/^947\d{8}$/', $digits) ? $digits : null;
    }

    /** Same number, whatever way it was typed. */
    public static function sameMobile(?string $a, ?string $b): bool
    {
        $na = self::normalizeMobile($a);
        return $na !== null && $na === self::normalizeMobile($b);
    }

    /**
     * Send SMS via TextWare API. Returns true only when the gateway accepted the message.
     */
    public function sendSms(string $phoneNumber, string $message): bool
    {
        // Never log login codes or report an unsent code as delivered.
        if (empty($this->password)) {
            Log::warning('SMS gateway is not configured.');
            return false;
        }

        $destination = self::normalizeMobile($phoneNumber);
        if ($destination === null) {
            Log::warning('SMS not sent: not a Sri Lankan mobile number.', ['number' => self::mask($phoneNumber)]);
            return false;
        }

        try {
            $response = Http::timeout(15)->retry(2, 500, throw: false)->get(config('services.textware.api_url') ?: 'https://msg.text-ware.com/send_sms.php', [
                'username' => $this->username,
                'password' => $this->password,
                'src'      => $this->senderId,
                'dst'      => $destination,
                'msg'      => $message,
                'dr'       => 1,
            ]);

            // The gateway answers HTTP 200 even when it refuses a message (wrong login, no credit,
            // bad number), with the reason in the body, so read the body too.
            $body = trim(mb_substr((string) $response->body(), 0, 300));
            $context = ['number' => self::mask($destination), 'status' => $response->status(), 'reply' => $body];

            if (!$response->successful() || self::looksLikeError($body)) {
                Log::error('SMS gateway did not accept the message.', $context);
                return false;
            }

            Log::info('SMS gateway accepted a message.', $context);
            return true;
        } catch (Exception $e) {
            Log::error('SMS gateway request failed.', ['number' => self::mask($destination), 'exception' => get_class($e), 'error' => $e->getMessage()]);
            return false;
        }
    }

    private static function looksLikeError(string $body): bool
    {
        // TextWare: "Operation success: <message id>" when accepted; otherwise e.g. "credit_over",
        // "invalid_sender", "invalid_login".
        return !preg_match('/^operation\s+success/i', $body);
    }

    private static function mask(?string $number): string
    {
        $d = preg_replace('/\D/', '', (string) $number);
        return strlen($d) > 4 ? str_repeat('*', strlen($d) - 4) . substr($d, -4) : '****';
    }
}
