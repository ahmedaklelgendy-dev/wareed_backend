<?php

namespace App\Services;

use App\Support\ApiException;
use Illuminate\Support\Facades\DB;

class LocationsService
{
    private ?array $govMap = null;
    private ?array $distMap = null;
    private bool $seeded = false;

    public function ensureSeeded(): void
    {
        if ($this->seeded) {
            return;
        }
        try {
            $count = (int) DB::table('governorates')->count();
            if ($count === 0) {
                $seed = $this->readSeedFile();
                foreach ($seed['governorates'] as $g) {
                    DB::table('governorates')->insertOrIgnore([
                        'id' => $g['id'],
                        'ar' => $g['ar'],
                        'en' => $g['en'],
                        'created_at' => now(),
                    ]);
                }
                foreach ($seed['districts'] as $d) {
                    DB::table('districts')->insertOrIgnore([
                        'id' => $d['id'],
                        'governorate_id' => $d['governorateId'],
                        'ar' => $d['ar'],
                        'en' => $d['en'],
                        'created_at' => now(),
                    ]);
                }
            }
            $this->seeded = true;
            $this->refreshCache();
        } catch (\Throwable) {
            $this->loadFromSeedMemory();
        }
    }

    public function refreshCache(): void
    {
        $govs = DB::table('governorates')->orderBy('id')->get(['id', 'ar', 'en']);
        $dists = DB::table('districts')->orderBy('id')->get(['id', 'governorate_id', 'ar', 'en']);

        $this->govMap = [];
        foreach ($govs as $g) {
            $this->govMap[$g->id] = ['id' => $g->id, 'ar' => $g->ar, 'en' => $g->en];
        }
        $this->distMap = [];
        foreach ($dists as $d) {
            $this->distMap[$d->id] = [
                'id' => $d->id,
                'governorateId' => $d->governorate_id,
                'ar' => $d->ar,
                'en' => $d->en,
            ];
        }
    }

    public function validate(?string $governorateId, ?string $districtId): ?string
    {
        $this->ensureLoaded();
        if ($governorateId === null && $districtId === null) {
            return null;
        }
        if ($governorateId === null) {
            return 'governorateId is required with districtId';
        }
        if (!isset($this->govMap[$governorateId])) {
            return 'unknown governorateId';
        }
        if ($districtId !== null) {
            $d = $this->distMap[$districtId] ?? null;
            if (!$d || $d['governorateId'] !== $governorateId) {
                return 'districtId does not belong to governorateId';
            }
        }
        return null;
    }

    public function describe(?string $governorateId, ?string $districtId): array
    {
        $this->ensureLoaded();
        return [
            'governorate' => ($governorateId !== null && isset($this->govMap[$governorateId]))
                ? $this->govMap[$governorateId]
                : null,
            'district' => ($districtId !== null && isset($this->distMap[$districtId]))
                ? $this->distMap[$districtId]
                : null,
        ];
    }

    public function listGovernorates(): array
    {
        $this->ensureSeeded();
        return array_values($this->govMap ?? []);
    }

    public function listDistricts(string $governorateId): array
    {
        $this->ensureSeeded();
        return array_values(array_filter(
            $this->distMap ?? [],
            fn (array $d) => $d['governorateId'] === $governorateId
        ));
    }

    public function adminListGovernorates(): array
    {
        $govs = $this->listGovernorates();
        $dMap = DB::table('districts')->selectRaw('governorate_id, count(*) as n')->groupBy('governorate_id')->pluck('n', 'governorate_id');
        $hMap = DB::table('hospitals')->selectRaw('governorate_id, count(*) as n')->groupBy('governorate_id')->pluck('n', 'governorate_id');
        $rMap = DB::table('posts')
            ->where('type', 'blood_request')
            ->where('status', 'open')
            ->where(fn ($q) => $q->whereNull('deadline')->orWhere('deadline', '>', now()))
            ->selectRaw('governorate_id, count(*) as n')
            ->groupBy('governorate_id')
            ->pluck('n', 'governorate_id');

        return array_map(fn (array $g) => array_merge($g, [
            'districtsCount' => (int) ($dMap[$g['id']] ?? 0),
            'hospitalsCount' => (int) ($hMap[$g['id']] ?? 0),
            'openRequestsCount' => (int) ($rMap[$g['id']] ?? 0),
        ]), $govs);
    }

    public function createGovernorate(array $input): array
    {
        $this->ensureSeeded();
        if (DB::table('governorates')->where('id', $input['id'])->exists()) {
            throw ApiException::conflict('invalid id');
        }
        DB::table('governorates')->insert([
            'id' => $input['id'],
            'ar' => $input['ar'],
            'en' => $input['en'],
            'created_at' => now(),
        ]);
        $this->refreshCache();
        return ['id' => $input['id'], 'ar' => $input['ar'], 'en' => $input['en']];
    }

    public function updateGovernorate(string $id, array $input): array
    {
        $this->ensureSeeded();
        $updated = DB::table('governorates')->where('id', $id)->update([
            'ar' => $input['ar'],
            'en' => $input['en'],
        ]);
        if (!$updated && !DB::table('governorates')->where('id', $id)->exists()) {
            throw ApiException::notFound('invalid governorateId');
        }
        $this->refreshCache();
        return ['id' => $id, 'ar' => $input['ar'], 'en' => $input['en']];
    }

    public function deleteGovernorate(string $id): array
    {
        $this->ensureSeeded();
        if (!DB::table('governorates')->where('id', $id)->delete()) {
            throw ApiException::notFound('invalid governorateId');
        }
        $this->refreshCache();
        return ['ok' => true];
    }

    public function createDistrict(array $input): array
    {
        $this->ensureSeeded();
        if (!DB::table('governorates')->where('id', $input['governorateId'])->exists()) {
            throw ApiException::notFound('invalid governorateId');
        }
        if (DB::table('districts')->where('id', $input['id'])->exists()) {
            throw ApiException::conflict('invalid id');
        }
        DB::table('districts')->insert([
            'id' => $input['id'],
            'governorate_id' => $input['governorateId'],
            'ar' => $input['ar'],
            'en' => $input['en'],
            'created_at' => now(),
        ]);
        $this->refreshCache();
        return [
            'id' => $input['id'],
            'governorateId' => $input['governorateId'],
            'ar' => $input['ar'],
            'en' => $input['en'],
        ];
    }

    public function updateDistrict(string $id, array $input): array
    {
        $this->ensureSeeded();
        if (!DB::table('districts')->where('id', $id)->exists()) {
            throw ApiException::notFound('invalid id');
        }
        $data = ['ar' => $input['ar'], 'en' => $input['en']];
        if (!empty($input['governorateId'])) {
            $data['governorate_id'] = $input['governorateId'];
        }
        DB::table('districts')->where('id', $id)->update($data);
        $row = DB::table('districts')->where('id', $id)->first();
        $this->refreshCache();
        return [
            'id' => $row->id,
            'governorateId' => $row->governorate_id,
            'ar' => $row->ar,
            'en' => $row->en,
        ];
    }

    public function deleteDistrict(string $id): array
    {
        $this->ensureSeeded();
        if (!DB::table('districts')->where('id', $id)->delete()) {
            throw ApiException::notFound('invalid id');
        }
        $this->refreshCache();
        return ['ok' => true];
    }

    private function ensureLoaded(): void
    {
        if ($this->govMap === null || $this->distMap === null) {
            $this->ensureSeeded();
        }
    }

    private function readSeedFile(): array
    {
        $path = base_path('database/data/egypt-locations.json');
        if (!file_exists($path)) {
            return ['governorates' => [], 'districts' => []];
        }
        return json_decode((string) file_get_contents($path), true) ?: ['governorates' => [], 'districts' => []];
    }

    private function loadFromSeedMemory(): void
    {
        $seed = $this->readSeedFile();
        $this->govMap = [];
        foreach ($seed['governorates'] as $g) {
            $this->govMap[$g['id']] = $g;
        }
        $this->distMap = [];
        foreach ($seed['districts'] as $d) {
            $this->distMap[$d['id']] = $d;
        }
    }
}
