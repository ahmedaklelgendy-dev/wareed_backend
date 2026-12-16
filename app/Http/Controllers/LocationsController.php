<?php

namespace App\Http\Controllers;

use App\Services\LocationsService;
use App\Support\Pagination;
use Illuminate\Http\Request;

class LocationsController
{
    public function __construct(private readonly LocationsService $locations) {}

    public function governorates(Request $request)
    {
        $rows = $this->locations->listGovernorates();
        if (!Pagination::wantsPage($request)) {
            return response()->json($rows);
        }
        $page = Pagination::parsePage($request);
        return response()->json(Pagination::toPaged(
            array_slice($rows, $page['offset'], $page['limit'] + 1),
            $page,
            count($rows)
        ));
    }

    public function districts(Request $request, string $id)
    {
        $rows = $this->locations->listDistricts($id);
        if (!Pagination::wantsPage($request)) {
            return response()->json($rows);
        }
        $page = Pagination::parsePage($request);
        return response()->json(Pagination::toPaged(
            array_slice($rows, $page['offset'], $page['limit'] + 1),
            $page,
            count($rows)
        ));
    }
}
