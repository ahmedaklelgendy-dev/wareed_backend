<?php

namespace App\Services;

use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PushService
{
    public function send(array $tokens, string $title, string $body, array $data = []): array
    {
        if (empty($tokens)) {
            return [];
        }

        $sa = $this->serviceAccount();
        if (!$sa) {
            return [];
        }

        $accessToken = $this->accessToken($sa);
        if (!$accessToken) {
            return [];
        }

        $projectId = $sa['project_id'];
        $url = "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send";
        $stringData = [];
        foreach ($data as $k => $v) {
            $stringData[(string) $k] = (string) $v;
        }

        $dead = [];
        foreach ($tokens as $token) {
            try {
                $res = Http::withToken($accessToken)->post($url, [
                    'message' => [
                        'token' => $token,
                        'notification' => [
                            'title' => $title,
                            'body' => $body,
                        ],
                        'data' => $stringData,
                        'android' => ['priority' => 'high'],
                    ],
                ]);

                if (!$res->successful()) {
                    $err = (string) $res->body();
                    if (str_contains($err, 'UNREGISTERED') || str_contains($err, 'INVALID_ARGUMENT')) {
                        $dead[] = $token;
                    }
                }
            } catch (\Throwable $e) {
                Log::error('[push] FCM send failed: ' . $e->getMessage());
            }
        }

        return $dead;
    }

    private function serviceAccount(): ?array
    {
        $json = (string) config('wareed.firebase.service_account_json', '');
        $path = (string) config('wareed.firebase.credentials_path', '');

        if ($json !== '') {
            $parsed = json_decode($json, true);
            return is_array($parsed) && !empty($parsed['project_id']) ? $parsed : null;
        }
        if ($path !== '' && is_file($path)) {
            $parsed = json_decode((string) file_get_contents($path), true);
            return is_array($parsed) && !empty($parsed['project_id']) ? $parsed : null;
        }
        return null;
    }

    private function accessToken(array $sa): ?string
    {
        return Cache::remember('fcm_oauth_token', 3000, function () use ($sa) {
            $now = time();
            $assertion = JWT::encode([
                'iss' => $sa['client_email'],
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => 'https://oauth2.googleapis.com/token',
                'iat' => $now,
                'exp' => $now + 3600,
            ], $sa['private_key'], 'RS256');

            $res = Http::asForm()->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $assertion,
            ]);

            return $res->successful() ? ($res->json('access_token') ?: null) : null;
        });
    }
}
