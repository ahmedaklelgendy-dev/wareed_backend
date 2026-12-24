<?php

namespace App\Http\Controllers;

use App\Mail\PasswordResetOtpMail;
use App\Services\LocationsService;
use App\Services\SecurityService;
use App\Services\SmsService;
use App\Support\ApiException;
use App\Support\Serializers;
use App\Support\Validation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

class AuthController
{
    public function __construct(
        private readonly SecurityService $security,
        private readonly LocationsService $locations,
        private readonly SmsService $sms
    ) {}

    public function register(Request $request)
    {
        $name = is_string($request->input('name')) ? trim($request->input('name')) : '';
        if ($name === '') {
            throw ApiException::validation('name is required');
        }
        $phone = Validation::normalizePhone($request->input('phone'));
        if (!$phone) {
            throw ApiException::validation('invalid phone number');
        }
        if (!is_string($request->input('email')) || trim($request->input('email')) === '') {
            throw ApiException::validation('email is required');
        }
        $email = Validation::normalizeEmail($request->input('email'));
        if (!$email) {
            throw ApiException::validation('invalid email');
        }
        $password = $request->input('password');
        if (!is_string($password) || strlen($password) < 8) {
            throw ApiException::validation('password must be at least 8 characters');
        }
        $bloodType = $request->input('bloodType');
        if (!is_string($bloodType) || !in_array($bloodType, Validation::BLOOD_TYPES, true)) {
            throw ApiException::validation('invalid bloodType');
        }
        $govId = $request->input('governorateId');
        $distId = $request->input('districtId');
        $govId = is_string($govId) && trim($govId) !== '' ? trim($govId) : null;
        $distId = is_string($distId) && trim($distId) !== '' ? trim($distId) : null;

        if ($err = $this->locations->validate($govId, $distId)) {
            throw ApiException::validation($err);
        }

        if (DB::table('users')->where('phone', $phone)->exists()) {
            throw ApiException::conflict('phone already registered');
        }
        if (DB::table('users')->where('email', $email)->exists()) {
            throw ApiException::conflict('email already registered');
        }

        try {
            $id = DB::table('users')->insertGetId([
                'name' => $name,
                'phone' => $phone,
                'email' => $email,
                'password_hash' => $this->security->hashPassword($password),
                'token_version' => 0,
                'blood_type' => $bloodType,
                'governorate_id' => $govId,
                'district_id' => $distId,
                'is_available' => true,
                'notifications_enabled' => true,
                'donations_count' => 0,
                'created_at' => now(),
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            // Lost a race on the phone/email unique index.
            if (DB::table('users')->where('email', $email)->exists()) {
                throw ApiException::conflict('email already registered');
            }
            if (DB::table('users')->where('phone', $phone)->exists()) {
                throw ApiException::conflict('phone already registered');
            }
            throw $e;
        }

        $user = DB::table('users')->where('id', $id)->first();
        return response()->json([
            'token' => $this->security->signToken((int) $user->id, (int) $user->token_version),
            'refreshToken' => $this->security->signRefreshToken((int) $user->id, (int) $user->token_version),
            'user' => Serializers::ownUser($user, $this->locations),
        ], 201);
    }

    public function login(Request $request)
    {
        $phone = Validation::normalizePhone($request->input('phone'));
        $password = $request->input('password');
        if (!$phone || !is_string($password)) {
            throw ApiException::validation('phone and password are required');
        }

        $user = DB::table('users')->where('phone', $phone)->first();
        if (!$user || !$this->security->verifyPassword($password, (string) $user->password_hash)) {
            throw ApiException::unauthorized('wrong phone or password');
        }

        return response()->json([
            'token' => $this->security->signToken((int) $user->id, (int) $user->token_version),
            'refreshToken' => $this->security->signRefreshToken((int) $user->id, (int) $user->token_version),
            'user' => Serializers::ownUser($user, $this->locations),
        ]);
    }

    /**
     * Anonymous guest session: creates a throwaway guest account and
     * returns the same token/user shape as login, so the app can browse
     * with a Bearer token. Guests are read-only: the registered.only
     * middleware rejects their write actions. The synthetic phone can
     * never be used to log in (it fails phone normalization) and the
     * password is random and unknown to anyone.
     */
    public function guest(Request $request)
    {
        $id = DB::table('users')->insertGetId([
            'name' => 'زائر',
            'phone' => 'guest_' . bin2hex(random_bytes(16)),
            'password_hash' => $this->security->hashPassword(bin2hex(random_bytes(32))),
            'token_version' => 0,
            'blood_type' => '',
            'governorate_id' => null,
            'district_id' => null,
            'is_available' => false,
            'notifications_enabled' => false,
            'donations_count' => 0,
            'is_guest' => true,
            'created_at' => now(),
        ]);

        $user = DB::table('users')->where('id', $id)->first();
        return response()->json([
            'token' => $this->security->signToken((int) $user->id, (int) $user->token_version),
            'refreshToken' => $this->security->signRefreshToken((int) $user->id, (int) $user->token_version),
            'user' => Serializers::ownUser($user, $this->locations),
        ], 201);
    }

    public function refresh(Request $request)
    {
        $refreshToken = is_string($request->input('refreshToken')) ? trim($request->input('refreshToken')) : '';
        if ($refreshToken === '') {
            throw ApiException::validation('invalid refresh token');
        }
        $payload = $this->security->verifyRefreshToken($refreshToken);
        if (!$payload) {
            throw ApiException::unauthorized('invalid refresh token');
        }
        $user = DB::table('users')->where('id', $payload['userId'])->first();
        if (!$user || (int) $user->token_version !== $payload['version']) {
            throw ApiException::unauthorized('invalid refresh token');
        }

        return response()->json([
            'token' => $this->security->signToken((int) $user->id, (int) $user->token_version),
            'refreshToken' => $this->security->signRefreshToken((int) $user->id, (int) $user->token_version),
            'user' => Serializers::ownUser($user, $this->locations),
        ]);
    }

    public function forgot(Request $request)
    {
        // Email flow (current app). The phone/SMS flow below stays for
        // older clients that still send {phone} instead of {email}.
        if ($request->has('email')) {
            return $this->forgotByEmail($request);
        }
        $phone = Validation::normalizePhone($request->input('phone'));
        if (!$phone) {
            throw ApiException::validation('invalid phone number');
        }
        $user = DB::table('users')->where('phone', $phone)->first();
        if (!$user) {
            return response()->json(['ok' => true]);
        }

        $recent = (int) DB::table('password_resets')
            ->where('user_id', $user->id)
            ->where('created_at', '>', now()->subHour())
            ->count();
        if ($recent >= Validation::SMS_PER_PHONE_PER_HOUR) {
            return response()->json(['ok' => true]);
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        DB::transaction(function () use ($user, $code) {
            DB::table('password_resets')->where('user_id', $user->id)->update(['used' => true]);
            DB::table('password_resets')->insert([
                'user_id' => $user->id,
                'code_hash' => $this->security->hashCode($code),
                'expires_at' => now()->addMinutes(10),
                'attempts' => 0,
                'used' => false,
                'created_at' => now(),
            ]);
        });

        try {
            $this->sms->send($phone, "كود استرجاع كلمة السر: {$code} (صالح 10 دقايق)");
        } catch (\Throwable $e) {
            Log::error('sms failed: ' . $e->getMessage());
        }

        return response()->json(config('app.env') === 'testing' ? ['ok' => true, 'devCode' => $code] : ['ok' => true]);
    }

    /**
     * POST /auth/forgot-password {email}
     * Always returns the same generic success so the endpoint cannot be
     * used to discover whether an email is registered. When the email
     * belongs to a real account, a 6-digit code (stored only as its
     * SHA-256 hash, valid 10 minutes) is emailed to it.
     */
    private function forgotByEmail(Request $request)
    {
        $email = Validation::normalizeEmail($request->input('email'));
        if (!$email) {
            return response()->json(['ok' => true]);
        }

        // Max ~3 codes/hour per email and per email+IP. Counted for every
        // well-formed email, registered or not, so limits reveal nothing.
        $emailKey = 'forgot-email:' . hash('sha256', $email);
        $emailIpKey = 'forgot-email-ip:' . hash('sha256', $email . '|' . ($request->ip() ?: 'unknown'));
        if (RateLimiter::tooManyAttempts($emailKey, Validation::EMAIL_OTP_PER_HOUR)
            || RateLimiter::tooManyAttempts($emailIpKey, Validation::EMAIL_OTP_PER_HOUR)) {
            return response()->json(['ok' => true]);
        }
        RateLimiter::hit($emailKey, 3600);
        RateLimiter::hit($emailIpKey, 3600);

        $user = DB::table('users')->where('email', $email)->first();
        if (!$user || !empty($user->is_guest)) {
            return response()->json(['ok' => true]);
        }

        $recent = (int) DB::table('password_reset_otps')
            ->where('email', $email)
            ->where('created_at', '>', now()->subHour())
            ->count();
        if ($recent >= Validation::EMAIL_OTP_PER_HOUR) {
            return response()->json(['ok' => true]);
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        DB::transaction(function () use ($email, $code) {
            // Invalidate every previous unused code for this email.
            DB::table('password_reset_otps')
                ->where('email', $email)
                ->whereNull('used_at')
                ->update(['used_at' => now(), 'updated_at' => now()]);
            DB::table('password_reset_otps')->insert([
                'email' => $email,
                'code_hash' => hash('sha256', $code),
                'attempts' => 0,
                'expires_at' => now()->addMinutes(10),
                'used_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        try {
            Mail::to($email)->send(new PasswordResetOtpMail($code, $user->name ?? null));
        } catch (\Throwable $e) {
            // Never leak mail/config problems to the caller.
            Log::error('password reset email failed: ' . $e->getMessage());
        }

        return response()->json(config('app.env') === 'testing' ? ['ok' => true, 'devCode' => $code] : ['ok' => true]);
    }

    public function reset(Request $request)
    {
        // Email flow (current app); phone/SMS below is for older clients.
        if ($request->has('email')) {
            return $this->resetByEmail($request);
        }
        $phone = Validation::normalizePhone($request->input('phone'));
        $code = trim((string) ($request->input('code') ?? ''));
        $newPassword = $request->input('newPassword');

        if (!$phone || $code === '') {
            throw ApiException::validation('phone and code are required');
        }
        if (!is_string($newPassword) || strlen($newPassword) < 8) {
            throw ApiException::validation('password must be at least 8 characters');
        }

        $user = DB::table('users')->where('phone', $phone)->first();
        if (!$user) {
            throw ApiException::validation('invalid or expired code');
        }

        $reset = DB::table('password_resets')
            ->where('user_id', $user->id)
            ->where('used', false)
            ->orderByDesc('id')
            ->first();

        if (!$reset || now()->gte($reset->expires_at) || (int) $reset->attempts >= 5) {
            throw ApiException::validation('invalid or expired code');
        }

        if (!hash_equals($this->security->hashCode($code), (string) $reset->code_hash)) {
            DB::table('password_resets')->where('id', $reset->id)->increment('attempts');
            throw ApiException::validation('invalid or expired code');
        }

        $changed = DB::transaction(function () use ($reset, $user, $newPassword) {
            $claimed = DB::table('password_resets')
                ->where('id', $reset->id)
                ->where('used', false)
                ->where('attempts', '<', 5)
                ->where('expires_at', '>', now())
                ->update(['used' => true]);
            if (!$claimed) {
                return false;
            }
            DB::table('users')->where('id', $user->id)->update([
                'password_hash' => $this->security->hashPassword($newPassword),
                'token_version' => DB::raw('token_version + 1'),
            ]);
            DB::table('password_resets')->where('user_id', $user->id)->update(['used' => true]);
            return true;
        });

        if (!$changed) {
            throw ApiException::validation('invalid or expired code');
        }

        return response()->json(['ok' => true]);
    }

    /**
     * POST /auth/reset-password {email, code, password}
     * (newPassword is also accepted, matching the legacy phone flow.)
     * Every code/email failure returns the same generic error. On success
     * the password is rehashed and token_version is bumped, which
     * invalidates every previously issued access/refresh token (ver claim).
     */
    private function resetByEmail(Request $request)
    {
        $email = Validation::normalizeEmail($request->input('email'));
        $code = is_string($request->input('code')) || is_numeric($request->input('code'))
            ? trim((string) $request->input('code'))
            : '';
        $newPassword = $request->input('password') ?? $request->input('newPassword');

        if (!is_string($newPassword) || strlen($newPassword) < 8) {
            throw ApiException::validation('password must be at least 8 characters');
        }
        if (!$email || $code === '') {
            throw ApiException::validation('invalid or expired code');
        }

        $user = DB::table('users')->where('email', $email)->first();
        if (!$user || !empty($user->is_guest)) {
            throw ApiException::validation('invalid or expired code');
        }

        $otp = DB::table('password_reset_otps')
            ->where('email', $email)
            ->whereNull('used_at')
            ->orderByDesc('id')
            ->first();

        if (!$otp || now()->gte($otp->expires_at) || (int) $otp->attempts >= 5) {
            throw ApiException::validation('invalid or expired code');
        }

        if (!hash_equals(hash('sha256', $code), (string) $otp->code_hash)) {
            DB::table('password_reset_otps')->where('id', $otp->id)
                ->update(['attempts' => DB::raw('attempts + 1'), 'updated_at' => now()]);
            throw ApiException::validation('invalid or expired code');
        }

        $changed = DB::transaction(function () use ($otp, $user, $email, $newPassword) {
            $claimed = DB::table('password_reset_otps')
                ->where('id', $otp->id)
                ->whereNull('used_at')
                ->where('attempts', '<', 5)
                ->where('expires_at', '>', now())
                ->update(['used_at' => now(), 'updated_at' => now()]);
            if (!$claimed) {
                return false;
            }
            DB::table('users')->where('id', $user->id)->update([
                'password_hash' => $this->security->hashPassword($newPassword),
                'token_version' => DB::raw('token_version + 1'),
            ]);
            DB::table('password_reset_otps')
                ->where('email', $email)
                ->whereNull('used_at')
                ->update(['used_at' => now(), 'updated_at' => now()]);
            DB::table('password_resets')->where('user_id', $user->id)->update(['used' => true]);
            return true;
        });

        if (!$changed) {
            throw ApiException::validation('invalid or expired code');
        }

        return response()->json(['ok' => true]);
    }
}
