<?php

namespace App\Services;

use App\Support\ApiException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Hash;

class SecurityService
{
    public function hashPassword(string $password): string
    {
        return Hash::make($password);
    }

    public function verifyPassword(string $password, string $stored): bool
    {
        if (str_starts_with($stored, '$')) {
            return Hash::check($password, $stored);
        }
        return false;
    }

    public function signToken(int $userId, int $version = 0): string
    {
        $now = time();
        $ttl = $this->parseTtl((string) env('ACCESS_TOKEN_TTL', '15m'), 900);
        return JWT::encode([
            'sub' => (string) $userId,
            'ver' => $version,
            'typ' => 'access',
            'iat' => $now,
            'exp' => $now + $ttl,
        ], $this->secret(), 'HS256');
    }

    public function signRefreshToken(int $userId, int $version = 0): string
    {
        $now = time();
        $ttl = $this->parseTtl((string) env('REFRESH_TOKEN_TTL', '30d'), 30 * 86400);
        return JWT::encode([
            'sub' => (string) $userId,
            'ver' => $version,
            'typ' => 'refresh',
            'iat' => $now,
            'exp' => $now + $ttl,
        ], $this->secret(), 'HS256');
    }

    public function verifyAccessToken(string $token): object
    {
        try {
            $decoded = JWT::decode($token, new Key($this->secret(), 'HS256'));
            if (($decoded->typ ?? null) === 'refresh') {
                throw ApiException::unauthorized('invalid token');
            }
            return $decoded;
        } catch (ApiException $e) {
            throw $e;
        } catch (\Throwable) {
            throw ApiException::unauthorized('invalid token');
        }
    }

    public function verifyRefreshToken(string $token): ?array
    {
        try {
            $decoded = JWT::decode($token, new Key($this->secret(), 'HS256'));
            if (($decoded->typ ?? null) !== 'refresh') {
                return null;
            }
            $userId = (int) ($decoded->sub ?? 0);
            $version = (int) ($decoded->ver ?? -1);
            if ($userId <= 0 || $version < 0) {
                return null;
            }
            return ['userId' => $userId, 'version' => $version];
        } catch (\Throwable) {
            return null;
        }
    }

    public function signAdminToken(string $username): string
    {
        $now = time();
        return JWT::encode([
            'sub' => 'admin:' . $username,
            'role' => 'admin',
            'name' => $username,
            'iat' => $now,
            'exp' => $now + 30 * 86400,
        ], $this->secret(), 'HS256');
    }

    public function verifyAdminToken(string $token): ?array
    {
        try {
            $decoded = JWT::decode($token, new Key($this->secret(), 'HS256'));
            if (($decoded->role ?? null) !== 'admin') {
                return null;
            }
            return ['name' => is_string($decoded->name ?? null) ? $decoded->name : 'admin'];
        } catch (\Throwable) {
            return null;
        }
    }

    public function hashCode(string $code): string
    {
        return hash_hmac('sha256', $code, $this->secret());
    }

    public function isAdminUserId(int $userId): bool
    {
        return in_array($userId, config('wareed.admin_user_ids', []), true);
    }

    private function secret(): string
    {
        $secret = trim((string) config('wareed.jwt_secret'));
        // Fail closed: never sign or verify with an empty or placeholder secret.
        if ($secret === '' || $secret === 'change-me-to-a-long-random-string') {
            throw new ApiException('server misconfigured', 503);
        }
        return $secret;
    }

    private function parseTtl(string $value, int $fallback): int
    {
        if (preg_match('/^(\d+)([smhd])$/', trim($value), $m)) {
            $n = (int) $m[1];
            return match ($m[2]) {
                's' => $n,
                'm' => $n * 60,
                'h' => $n * 3600,
                'd' => $n * 86400,
                default => $fallback,
            };
        }
        return is_numeric($value) ? (int) $value : $fallback;
    }
}
