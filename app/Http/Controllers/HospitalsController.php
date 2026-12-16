<?php

namespace App\Http\Controllers;

use App\Services\LocationsService;
use App\Support\ApiException;
use App\Support\Pagination;
use App\Support\Serializers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class HospitalsController
{
    public function __construct(private readonly LocationsService $locations) {}

    public static function format(object $h): array
    {
        return [
            'id' => (int) $h->id,
            'name' => $h->name_ar,
            'nameAr' => $h->name_ar,
            'nameEn' => $h->name_en,
            'governorateId' => $h->governorate_id,
            'districtId' => $h->district_id,
            'latitude' => (float) $h->latitude,
            'longitude' => (float) $h->longitude,
            'isActive' => (bool) $h->is_active,
            'isVerified' => $h->verified_at !== null,
            'dataCredit' => Serializers::dataCredit($h->source ?? null),
        ];
    }

    public function index(Request $request)
    {
        $govId = $request->query('governorateId');
        if (!is_string($govId) || trim($govId) === '') {
            throw ApiException::validation('governorateId is required');
        }
        $distId = $request->query('districtId');
        $distId = is_string($distId) && trim($distId) !== '' ? trim($distId) : null;

        if ($err = $this->locations->validate($govId, $distId)) {
            throw ApiException::validation($err);
        }

        $base = DB::table('hospitals')
            ->where('is_active', true)
            ->where('governorate_id', $govId)
            ->when($distId !== null, fn ($q) => $q->where('district_id', $distId))
            ->orderBy('name_ar');

        if (!Pagination::wantsPage($request)) {
            return response()->json($base->get()->map(fn ($h) => self::format($h))->all());
        }

        $page = Pagination::parsePage($request);
        $total = (int) (clone $base)->count();
        $rows = (clone $base)->offset($page['offset'])->limit($page['limit'] + 1)->get()->all();
        $paged = Pagination::toPaged($rows, $page, $total);
        $paged['items'] = array_map(fn ($h) => self::format($h), $paged['items']);
        return response()->json($paged);
    }
}
