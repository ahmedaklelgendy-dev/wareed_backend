<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class SmsService
{
    public function send(string $phone, string $text): void
    {
        $provider = strtolower((string) config('wareed.sms.provider', ''));

        if ($provider === 'twilio') {
            $sid = (string) config('wareed.sms.twilio_account_sid');
            $token = (string) config('wareed.sms.twilio_auth_token');
            $from = (string) config('wareed.sms.twilio_from');

            if ($sid === '' || $token === '' || $from === '') {
                throw new RuntimeException('twilio is not fully configured');
            }

            $e164 = str_starts_with($phone, '+') ? $phone : '+2' . $phone;
            $res = Http::withBasicAuth($sid, $token)
                ->asForm()
                ->post("https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json", [
                    'To' => $e164,
                    'From' => $from,
                    'Body' => $text,
                ]);

            if (!$res->successful()) {
                throw new RuntimeException('twilio responded ' . $res->status());
            }
            return;
        }

        if ($provider !== '') {
            throw new RuntimeException('unknown SMS_PROVIDER: ' . $provider);
        }

        if (config('app.env') === 'production') {
            throw new RuntimeException('SMS provider not configured');
        }

        Log::info("[sms:dev] to {$phone}: {$text}");
    }
}
