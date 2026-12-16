<?php

namespace App\Services;

use App\Support\Validation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class TickerService
{
    private const ALL_PARTS = ['pledges', 'donations', 'posts'];
    private const MAX_LIMIT = 25;

    public function __construct(private readonly LocationsService $locations) {}

    public function getSettings(): array
    {
        try {
            $row = DB::table('app_config')->where('id', 1)->first(['ticker_enabled', 'ticker_limit', 'ticker_source']);
            if ($row) {
                $sources = self::parseSources($row->ticker_source) ?? self::ALL_PARTS;
                $limit = is_numeric($row->ticker_limit) ? min(25, max(1, (int) $row->ticker_limit)) : 15;
                return [
                    'enabled' => (bool) $row->ticker_enabled,
                    'limit' => $limit,
                    'source' => count($sources) === count(self::ALL_PARTS) ? 'all' : implode(',', $sources),
                    'sources' => $sources,
                ];
            }
        } catch (\Throwable) {
        }
        return ['enabled' => true, 'limit' => 15, 'source' => 'all', 'sources' => self::ALL_PARTS];
    }

    public function updateSettings(array $input): array
    {
        $current = $this->getSettings();
        $nextSources = (isset($input['sources']) ? self::parseSources($input['sources']) : null)
            ?? (isset($input['source']) ? self::parseSources($input['source']) : null)
            ?? $current['sources'];

        $next = [
            'enabled' => array_key_exists('enabled', $input) ? (bool) $input['enabled'] : $current['enabled'],
            'limit' => isset($input['limit']) ? min(25, max(1, (int) $input['limit'])) : $current['limit'],
            'source' => count($nextSources) === count(self::ALL_PARTS) ? 'all' : implode(',', $nextSources),
            'sources' => $nextSources,
        ];

        DB::table('app_config')->updateOrInsert(['id' => 1], [
            'ticker_enabled' => $next['enabled'],
            'ticker_limit' => $next['limit'],
            'ticker_source' => $next['source'],
            'updated_at' => now(),
        ]);

        $this->invalidate();
        return $next;
    }

    public function recent(?string $limitParam, string $lang = 'ar'): array
    {
        $cfg = $this->getSettings();
        $parsed = is_numeric($limitParam) && (int) $limitParam > 0 ? (int) $limitParam : $cfg['limit'];
        $size = min($cfg['limit'], min(self::MAX_LIMIT, max(1, $parsed)));
        $cacheKey = "ticker:{$lang}:{$cfg['source']}:{$size}:" . ($cfg['enabled'] ? '1' : '0');

        return Cache::remember($cacheKey, 60, function () use ($cfg, $size, $lang) {
            $items = [];
            if ($cfg['enabled']) {
                if (in_array('pledges', $cfg['sources'], true)) {
                    $items = array_merge($items, $this->pledges($size, $lang));
                }
                if (in_array('donations', $cfg['sources'], true)) {
                    $items = array_merge($items, $this->donations($size, $lang));
                }
                if (in_array('posts', $cfg['sources'], true)) {
                    $items = array_merge($items, $this->communityPosts($size, $lang));
                }
                usort($items, function ($a, $b) {
                    $cmp = strcmp((string) ($b['donatedAt'] ?? ''), (string) ($a['donatedAt'] ?? ''));
                    return $cmp !== 0 ? $cmp : ($b['id'] <=> $a['id']);
                });
                $items = array_slice($items, 0, $size);
            }
            return [
                'enabled' => $cfg['enabled'],
                'limit' => $cfg['limit'],
                'source' => $cfg['source'],
                'sources' => $cfg['sources'],
                'items' => array_values($items),
            ];
        });
    }

    public function invalidate(): void
    {
        Cache::flush();
    }

    public static function parseSources(mixed $raw): ?array
    {
        if (is_array($raw)) {
            $picked = array_values(array_filter(self::ALL_PARTS, fn ($p) => in_array($p, $raw, true)));
            return !empty($picked) ? $picked : null;
        }
        if (!is_string($raw)) {
            return null;
        }
        $trimmed = strtolower(trim($raw));
        if ($trimmed === '' || $trimmed === 'all') {
            return self::ALL_PARTS;
        }
        $parts = array_values(array_filter(array_map('trim', explode(',', $trimmed))));
        if (empty($parts)) {
            return null;
        }
        foreach ($parts as $p) {
            if (!in_array($p, self::ALL_PARTS, true)) {
                return null;
            }
        }
        return array_values(array_filter(self::ALL_PARTS, fn ($p) => in_array($p, $parts, true)));
    }

    private function pledges(int $size, string $lang): array
    {
        $rows = DB::table('pledges as pl')
            ->join('posts as p', fn ($j) => $j->on('p.id', '=', 'pl.post_id')->where('p.type', '=', 'blood_request'))
            ->join('users as u', 'u.id', '=', 'pl.donor_id')
            ->where('pl.status', 'donated')
            ->where('pl.show_in_ticker', true)
            ->orderByDesc('pl.updated_at')
            ->orderByDesc('pl.post_id')
            ->limit($size)
            ->get([
                'pl.post_id as id', 'u.name as donor_name', 'u.blood_type as donor_blood_type',
                'u.governorate_id as donor_governorate_id', 'u.district_id as donor_district_id',
                'p.governorate_id as request_governorate_id', 'p.district_id as request_district_id',
                'p.hospital_name', 'pl.updated_at as donated_at',
            ]);

        return $rows->map(fn ($r) => [
            'id' => (int) $r->id,
            'kind' => 'blood_donation',
            'donorName' => $this->maskName($r->donor_name),
            'bloodType' => $r->donor_blood_type,
            'city' => $this->city($r->donor_governorate_id ?? $r->request_governorate_id, $r->donor_district_id ?? $r->request_district_id, $lang),
            'snippet' => $this->truncate($r->hospital_name, 42),
            'donatedAt' => Validation::iso($r->donated_at),
        ])->all();
    }

    private function donations(int $size, string $lang): array
    {
        $rows = DB::table('donation_receipts as r')
            ->join('donation_cases as c', 'c.id', '=', 'r.donation_id')
            ->join('users as u', 'u.id', '=', 'r.user_id')
            ->where('c.show_in_ticker', true)
            ->orderByDesc('r.created_at')
            ->orderByDesc('r.id')
            ->limit($size)
            ->get(['r.id', 'u.name as donor_name', 'c.title as case_title', 'c.governorate_id', 'r.created_at as donated_at']);

        return $rows->map(fn ($r) => [
            'id' => (int) $r->id,
            'kind' => 'money_donation',
            'donorName' => $this->maskName($r->donor_name),
            'bloodType' => null,
            'city' => $this->city($r->governorate_id, null, $lang),
            'snippet' => $this->truncate($r->case_title, 44),
            'donatedAt' => Validation::iso($r->donated_at),
        ])->all();
    }

    private function communityPosts(int $size, string $lang): array
    {
        $rows = DB::table('posts as p')
            ->join('users as u', 'u.id', '=', 'p.author_id')
            ->where('p.type', 'normal')
            ->where('p.status', 'open')
            ->whereNotNull('p.text')
            ->where('p.text', '<>', '')
            ->orderByDesc('p.created_at')
            ->orderByDesc('p.id')
            ->limit($size)
            ->get(['p.id', 'u.name as author_name', 'p.text', 'u.governorate_id', 'u.district_id', 'p.created_at']);

        return $rows->map(fn ($r) => [
            'id' => (int) $r->id,
            'kind' => 'post',
            'donorName' => $this->maskName($r->author_name),
            'bloodType' => null,
            'city' => $this->city($r->governorate_id, $r->district_id, $lang),
            'snippet' => $this->truncate($r->text, 54),
            'donatedAt' => Validation::iso($r->created_at),
        ])->filter(fn ($i) => $i['snippet'] !== null)->values()->all();
    }

    private function maskName(?string $value): string
    {
        $name = trim((string) $value);
        if ($name === '' || preg_match('/^(anonymous|unknown|مجهول|غير معروف|متبرع( كريم)?|فاعل خير)$/iu', $name)) {
            return 'متبرع كريم';
        }
        $parts = preg_split('/\s+/u', $name);
        if (!$parts || count($parts) === 1) {
            return $name;
        }
        $last = end($parts);
        return $parts[0] . ' ' . mb_substr($last, 0, 1) . '.';
    }

    private function truncate(?string $value, int $max = 56): ?string
    {
        $clean = trim((string) preg_replace('/\s+/u', ' ', (string) $value));
        if ($clean === '') {
            return null;
        }
        return mb_strlen($clean) > $max ? rtrim(mb_substr($clean, 0, $max - 1)) . '…' : $clean;
    }

    private function city(?string $govId, ?string $distId, string $lang): ?string
    {
        $place = $this->locations->describe($govId, $distId);
        return ($place['district'][$lang] ?? null) ?: ($place['governorate'][$lang] ?? null);
    }
}
