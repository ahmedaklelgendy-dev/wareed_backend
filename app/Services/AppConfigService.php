<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class AppConfigService
{
    private const DEFAULTS = [
        'android_min_version' => '1.0.0',
        'android_latest_version' => '1.0.0',
        'ios_min_version' => '1.0.0',
        'ios_latest_version' => '1.0.0',
        'force_update' => false,
        'android_url' => '',
        'ios_url' => '',
        'message_ar' => 'يتوفر تحديث جديد للتطبيق. يرجى التحديث للمتابعة.',
        'message_en' => 'A new version of the app is available. Please update to continue.',
    ];

    public function get(?string $version = null, ?string $platform = null, string $lang = 'ar'): array
    {
        $row = $this->readRow();
        $lang = $lang === 'en' ? 'en' : 'ar';
        $platform = $platform === 'ios' ? 'ios' : 'android';

        $minVersion = $platform === 'ios' ? $row['ios_min_version'] : $row['android_min_version'];
        $latestVersion = $platform === 'ios' ? $row['ios_latest_version'] : $row['android_latest_version'];
        $cleanVersion = ($version !== null && preg_match('/^\d+\.\d+\.\d+$/', trim($version))) ? trim($version) : null;

        $updateAvailable = $cleanVersion !== null && version_compare($cleanVersion, $latestVersion, '<');
        $updateRequired = $cleanVersion !== null
            ? (version_compare($cleanVersion, $minVersion, '<') || ($row['force_update'] && version_compare($cleanVersion, $latestVersion, '<')))
            : (bool) $row['force_update'];

        $storeUrl = $platform === 'ios'
            ? ($row['ios_url'] ?: $row['android_url'])
            : ($row['android_url'] ?: $row['ios_url']);

        return [
            'platform' => $platform,
            'minVersion' => $minVersion,
            'latestVersion' => $latestVersion,
            'android' => [
                'minVersion' => $row['android_min_version'],
                'latestVersion' => $row['android_latest_version'],
                'url' => $row['android_url'],
            ],
            'ios' => [
                'minVersion' => $row['ios_min_version'],
                'latestVersion' => $row['ios_latest_version'],
                'url' => $row['ios_url'],
            ],
            'forceUpdate' => (bool) $row['force_update'],
            'updateAvailable' => $updateAvailable,
            'updateRequired' => $updateRequired,
            'updateUrl' => [
                'android' => $row['android_url'],
                'ios' => $row['ios_url'],
            ],
            'storeUrl' => $storeUrl,
            'message' => [
                'ar' => $row['message_ar'],
                'en' => $row['message_en'],
            ],
            'localizedMessage' => $lang === 'en' ? $row['message_en'] : $row['message_ar'],
        ];
    }

    public function update(array $input): array
    {
        $current = $this->readRow();
        $next = [
            'android_min_version' => $input['androidMinVersion'] ?? $input['minVersion'] ?? $current['android_min_version'],
            'android_latest_version' => $input['androidLatestVersion'] ?? $input['latestVersion'] ?? $current['android_latest_version'],
            'ios_min_version' => $input['iosMinVersion'] ?? $input['minVersion'] ?? $current['ios_min_version'],
            'ios_latest_version' => $input['iosLatestVersion'] ?? $input['latestVersion'] ?? $current['ios_latest_version'],
            'force_update' => array_key_exists('forceUpdate', $input) ? (bool) $input['forceUpdate'] : $current['force_update'],
            'android_url' => $input['androidUrl'] ?? $current['android_url'],
            'ios_url' => $input['iosUrl'] ?? $current['ios_url'],
            'message_ar' => $input['messageAr'] ?? $current['message_ar'],
            'message_en' => $input['messageEn'] ?? $current['message_en'],
            'updated_at' => now(),
        ];

        DB::table('app_config')->updateOrInsert(['id' => 1], $next);
        return $this->get();
    }

    private function readRow(): array
    {
        try {
            $row = DB::table('app_config')->where('id', 1)->first();
            if ($row) {
                return [
                    'android_min_version' => $row->android_min_version,
                    'android_latest_version' => $row->android_latest_version,
                    'ios_min_version' => $row->ios_min_version,
                    'ios_latest_version' => $row->ios_latest_version,
                    'force_update' => (bool) $row->force_update,
                    'android_url' => $row->android_url,
                    'ios_url' => $row->ios_url,
                    'message_ar' => $row->message_ar,
                    'message_en' => $row->message_en,
                ];
            }
        } catch (\Throwable) {
        }
        return self::DEFAULTS;
    }
}
