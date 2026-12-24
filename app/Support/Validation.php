<?php

namespace App\Support;

use Carbon\Carbon;

class Validation
{
    public const BLOOD_TYPES = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
    public const URGENCIES = ['critical', 'within_24h', 'scheduled'];
    public const MAX_BAGS = 20;
    public const REPORT_REASONS = ['spam', 'fake', 'abusive', 'sensitive_info', 'other'];
    public const MAX_NOTIFY_RECIPIENTS = 1000;
    public const SMS_PER_PHONE_PER_HOUR = 3;
    public const EMAIL_OTP_PER_HOUR = 3;

    /** Days a donor must wait between donations (matches the app cycle). */
    public const DONATION_COOLDOWN_DAYS = 60;

    /** When this user may donate again, or null if they already can. */
    public static function nextDonationAt(mixed $lastDonationAt): ?Carbon
    {
        if ($lastDonationAt === null || $lastDonationAt === '') {
            return null;
        }
        $next = Carbon::parse($lastDonationAt)->addDays(self::DONATION_COOLDOWN_DAYS);
        return $next->isFuture() ? $next : null;
    }

    public static function iso(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        return Carbon::parse($value)->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    public static function isStr(mixed $v): bool
    {
        return is_string($v) && trim($v) !== '';
    }

    public static function normalizePhone(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $arabicDigits = ['٠','١','٢','٣','٤','٥','٦','٧','٨','٩','۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
        $latinDigits  = ['0','1','2','3','4','5','6','7','8','9','0','1','2','3','4','5','6','7','8','9'];
        $s = str_replace($arabicDigits, $latinDigits, trim($raw));
        $digits = preg_replace('/[^\d+]/', '', $s);
        if ($digits === null) {
            return null;
        }
        if (str_starts_with($digits, '+20')) {
            $digits = '0' . substr($digits, 3);
        } elseif (str_starts_with($digits, '0020')) {
            $digits = '0' . substr($digits, 4);
        } elseif (str_starts_with($digits, '20') && strlen($digits) === 12) {
            $digits = '0' . substr($digits, 2);
        }
        if (preg_match('/^01[0125]\d{8}$/', $digits)) {
            return $digits;
        }
        if (preg_match('/^\+?\d{10,15}$/', $digits)) {
            return $digits;
        }
        return null;
    }

    /**
     * Normalized (trimmed, lower-cased) email, or null when invalid.
     * Capped at 191 chars to match the users.email unique column.
     */
    public static function normalizeEmail(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $email = strtolower(trim($raw));
        if ($email === '' || strlen($email) > 191 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }
        return $email;
    }

    public static function parseId(mixed $raw): int
    {
        if (!is_numeric($raw) || !preg_match('/^\d+$/', (string) $raw) || (int) $raw < 1) {
            throw ApiException::validation('invalid id');
        }
        return (int) $raw;
    }
}
