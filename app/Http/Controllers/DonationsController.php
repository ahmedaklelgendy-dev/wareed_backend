<?php

namespace App\Http\Controllers;

use App\Services\LocationsService;
use App\Services\TickerService;
use App\Services\UploadService;
use App\Support\ApiException;
use App\Support\Messages;
use App\Support\Pagination;
use App\Support\Validation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DonationsController
{
    public function __construct(
        private readonly LocationsService $locations,
        private readonly TickerService $ticker,
        private readonly UploadService $upload
    ) {}

    public function formatDonation(object $row, string $lang): array
    {
        $gov = $this->locations->describe($row->governorate_id, null)['governorate'];
        return [
            'id' => (int) $row->id,
            'title' => $row->title,
            'description' => $row->description,
            'hospitalName' => $row->hospital_name,
            'governorateId' => $row->governorate_id,
            'governorateName' => $gov[$lang] ?? null,
            'imageUrl' => $row->image_url,
            'reportImageUrl' => $row->report_image_url,
            'goalAmount' => (int) $row->goal_amount,
            'collectedAmount' => (int) $row->collected_amount,
            'donorsCount' => (int) $row->donors_count,
            'transferLabel' => $row->transfer_label,
            'transferNumber' => $row->transfer_number,
            'transferType' => $row->transfer_type,
            'showInTicker' => (bool) $row->show_in_ticker,
            'status' => $row->status,
            'completedAt' => Validation::iso($row->completed_at),
            'createdAt' => Validation::iso($row->created_at),
        ];
    }

    public function index(Request $request)
    {
        $lang = Messages::langOf($request);
        $limit = min(max((int) $request->query('limit', 20) ?: 20, 1), 100);
        $page = Pagination::parsePageNumber($request->query('page'));
        $before = $request->query('before');
        $hasPage = $request->query->has('page');

        $total = (int) DB::table('donation_cases')->count();
        $query = DB::table('donation_cases')->orderByDesc('id');
        if ($before !== null && is_numeric($before)) {
            $query->where('id', '<', (int) $before);
        } elseif ($hasPage) {
            $query->offset(($page - 1) * $limit);
        }
        $rows = $query->limit($limit)->get();
        $last = $rows->last();

        return response()->json([
            'items' => $rows->map(fn ($r) => $this->formatDonation($r, $lang))->all(),
            'nextBefore' => $rows->count() === $limit && $last ? (int) $last->id : null,
            'pagination' => Pagination::pageMeta($total, $page, $limit),
        ]);
    }

    public function ticker(Request $request)
    {
        $limit = is_string($request->query('limit')) ? $request->query('limit') : null;
        return response()->json($this->ticker->recent($limit, Messages::langOf($request)));
    }

    public function show(Request $request, string $id)
    {
        $user = $request->attributes->get('auth_user');
        $lang = Messages::langOf($request);
        $row = $this->need($id);

        $receipt = DB::table('donation_receipts')
            ->where('donation_id', $row->id)
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->first();

        $updates = DB::table('donation_updates')
            ->where('case_id', $row->id)
            ->orderByDesc('id')
            ->get()
            ->map(fn ($u) => [
                'id' => (int) $u->id,
                'text' => $u->text,
                'createdAt' => Validation::iso($u->created_at),
            ])->all();

        return response()->json(array_merge($this->formatDonation($row, $lang), [
            'myReceipt' => $receipt ? [
                'id' => (int) $receipt->id,
                'imageUrl' => $receipt->image_url,
                'createdAt' => Validation::iso($receipt->created_at),
            ] : null,
            'updates' => $updates,
        ]));
    }

    public function addReceipt(Request $request, string $id)
    {
        $user = $request->attributes->get('auth_user');
        $row = $this->need($id);
        $dataUrl = $request->input('dataUrl');
        if (!is_string($dataUrl) || trim($dataUrl) === '') {
            throw ApiException::validation('invalid image');
        }
        $saved = $this->upload->save($dataUrl);
        $recId = DB::table('donation_receipts')->insertGetId([
            'donation_id' => $row->id,
            'user_id' => $user->id,
            'image_url' => $saved['url'],
            'created_at' => now(),
        ]);
        $rec = DB::table('donation_receipts')->where('id', $recId)->first();
        $this->ticker->invalidate();

        return response()->json([
            'id' => (int) $rec->id,
            'imageUrl' => $rec->image_url,
            'createdAt' => Validation::iso($rec->created_at),
        ], 201);
    }

    private function need(string $id): object
    {
        if (!preg_match('/^\d+$/', $id)) {
            throw ApiException::notFound('donation not found');
        }
        $row = DB::table('donation_cases')->where('id', (int) $id)->first();
        if (!$row) {
            throw ApiException::notFound('donation not found');
        }
        return $row;
    }
}
