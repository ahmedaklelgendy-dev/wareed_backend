<?php

namespace App\Http\Controllers;

use App\Services\LocationsService;
use App\Services\NotificationsService;
use App\Services\TickerService;
use App\Support\ApiException;
use App\Support\Pagination;
use App\Support\Serializers;
use App\Support\Validation;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RequestsController
{
    public function __construct(
        private readonly LocationsService $locations,
        private readonly NotificationsService $notifications,
        private readonly TickerService $ticker
    ) {}

    public function index(Request $request)
    {
        $user = $request->attributes->get('auth_user');
        $filter = (string) $request->query('filter', 'all');
        if (!in_array($filter, ['all', 'urgent', 'my_blood', 'nearby'], true)) {
            throw ApiException::validation('invalid filter');
        }
        if ($filter === 'nearby' && !$user->governorate_id) {
            throw ApiException::validation('set your governorate in the profile first');
        }

        $limit = min(max((int) $request->query('limit', 20) ?: 20, 1), 50);
        $page = Pagination::parsePageNumber($request->query('page'));
        $hasPage = $request->query->has('page');
        $cursor = $request->query('cursor');
        $before = $request->query('before');
        $search = is_string($request->query('search')) ? trim($request->query('search')) : '';
        $bloodType = $request->query('bloodType');
        $govId = $request->query('governorateId');
        $distId = $request->query('districtId');

        $hiddenIds = DB::table('reports')->where('reporter_id', $user->id)->pluck('post_id')->all();

        $base = DB::table('posts')
            ->where('type', 'blood_request')
            ->where('status', 'open')
            ->where(fn ($q) => $q->whereNull('deadline')->orWhere('deadline', '>', now()))
            ->when(!empty($hiddenIds), fn ($q) => $q->whereNotIn('id', $hiddenIds));

        if ($filter === 'urgent') {
            $base->whereIn('urgency', ['critical', 'within_24h']);
        } elseif ($filter === 'my_blood') {
            $base->where('blood_type', $user->blood_type);
        } elseif ($filter === 'nearby') {
            $base->where('governorate_id', $user->governorate_id);
        }

        if (is_string($bloodType) && in_array($bloodType, Validation::BLOOD_TYPES, true)) {
            $base->where('blood_type', $bloodType);
        }
        if (is_string($govId) && $govId !== '') {
            $base->where('governorate_id', $govId);
        }
        if (is_string($distId) && $distId !== '') {
            $base->where('district_id', $distId);
        }
        if ($search !== '') {
            $like = '%' . $search . '%';
            $authorIds = DB::table('users')->where('name', 'like', $like)->pluck('id')->all();
            $base->where(function ($q) use ($like, $authorIds) {
                $q->where('hospital_name', 'like', $like)
                    ->orWhere('notes', 'like', $like)
                    ->orWhere('blood_type', 'like', $like);
                if (!empty($authorIds)) {
                    $q->orWhereIn('author_id', $authorIds);
                }
            });
        }

        $total = (int) (clone $base)->count();

        $query = (clone $base)
            ->orderByRaw("CASE WHEN urgency = 'critical' THEN 0 ELSE 1 END ASC")
            ->orderByDesc('id');

        if (is_string($cursor) && preg_match('/^([01])-(\d+)$/', $cursor, $m)) {
            $rank = (int) $m[1];
            $cid = (int) $m[2];
            $query->whereRaw("(CASE WHEN urgency = 'critical' THEN 0 ELSE 1 END > ? OR (CASE WHEN urgency = 'critical' THEN 0 ELSE 1 END = ? AND id < ?))", [$rank, $rank, $cid]);
        } elseif ($before !== null && is_numeric($before)) {
            $beforeRow = DB::table('posts')->where('id', (int) $before)->where('type', 'blood_request')->first();
            if (!$beforeRow) {
                throw ApiException::validation('invalid before');
            }
            $rank = $beforeRow->urgency === 'critical' ? 0 : 1;
            $query->whereRaw("(CASE WHEN urgency = 'critical' THEN 0 ELSE 1 END > ? OR (CASE WHEN urgency = 'critical' THEN 0 ELSE 1 END = ? AND id < ?))", [$rank, $rank, (int) $beforeRow->id]);
        } elseif ($hasPage) {
            $query->offset(($page - 1) * $limit);
        }

        $rows = $query->limit($limit)->get();
        $last = $rows->last();

        return response()->json([
            'items' => $this->decorate($rows->all(), (int) $user->id),
            'nextCursor' => $rows->count() === $limit && $last
                ? (($last->urgency === 'critical' ? '0-' : '1-') . $last->id)
                : null,
            'nextBefore' => $rows->count() === $limit && $last ? (int) $last->id : null,
            'pagination' => Pagination::pageMeta($total, $page, $limit),
        ]);
    }

    public function mine(Request $request)
    {
        $user = $request->attributes->get('auth_user');
        $tab = (string) $request->query('tab', 'all');
        if (!in_array($tab, ['all', 'active', 'completed', 'cancelled'], true)) {
            throw ApiException::validation('invalid tab');
        }

        $base = DB::table('posts')->where('type', 'blood_request')->where('author_id', $user->id);
        if ($tab === 'active') {
            $base->where('status', 'open')->where(fn ($q) => $q->whereNull('deadline')->orWhere('deadline', '>', now()));
        } elseif ($tab === 'completed') {
            $base->where(fn ($q) => $q->where('status', 'fulfilled')->orWhere(fn ($q2) => $q2->where('status', 'open')->whereNotNull('deadline')->where('deadline', '<=', now())));
        } elseif ($tab === 'cancelled') {
            $base->where('status', 'cancelled');
        }

        if (!Pagination::wantsPage($request)) {
            $rows = (clone $base)->orderByDesc('id')->get();
            return response()->json(['items' => $this->decorate($rows->all(), (int) $user->id)]);
        }

        $page = Pagination::parsePage($request);
        $total = (int) (clone $base)->count();
        $rows = (clone $base)->orderByDesc('id')->offset($page['offset'])->limit($page['limit'] + 1)->get()->all();
        $paged = Pagination::toPaged($rows, $page, $total);
        $paged['items'] = $this->decorate($paged['items'], (int) $user->id);
        return response()->json($paged);
    }

    public function myPledges(Request $request)
    {
        $user = $request->attributes->get('auth_user');
        $status = $request->query('status');
        if ($status !== null && !in_array($status, ['on_the_way', 'donated', 'cancelled'], true)) {
            throw ApiException::validation('invalid status');
        }

        $page = Pagination::parsePage($request);
        $base = DB::table('pledges as pl')
            ->join('posts as p', 'p.id', '=', 'pl.post_id')
            ->where('pl.donor_id', $user->id)
            ->where('p.type', 'blood_request')
            ->when($status !== null, fn ($q) => $q->where('pl.status', $status));

        $total = (int) (clone $base)->count();
        $rows = (clone $base)
            ->orderByDesc('pl.updated_at')
            ->offset($page['offset'])
            ->limit($page['limit'] + 1)
            ->get(['p.*', 'pl.status as pledge_status', 'pl.created_at as pledge_created_at', 'pl.updated_at as pledge_updated_at'])
            ->all();

        $paged = Pagination::toPaged($rows, $page, $total);
        $decorated = $this->decorate($paged['items'], (int) $user->id);
        $paged['items'] = array_map(fn ($row, $reqObj) => [
            'status' => $row->pledge_status,
            'createdAt' => Validation::iso($row->pledge_created_at),
            'updatedAt' => Validation::iso($row->pledge_updated_at),
            'request' => $reqObj,
        ], $paged['items'], $decorated);

        return response()->json($paged);
    }

    public function store(Request $request)
    {
        $user = $request->attributes->get('auth_user');
        $body = $request->all();
        if (array_key_exists('bagsCollected', $body)) {
            throw ApiException::validation('bagsCollected cannot be set on create');
        }

        $data = $this->buildWriteData($body, null);
        $data['author_id'] = $user->id;
        $data['type'] = 'blood_request';
        $data['status'] = 'open';
        $data['bags_collected'] = 0;
        $data['created_at'] = now();

        $id = DB::table('posts')->insertGetId($data);
        $row = DB::table('posts')->where('id', $id)->first();

        $recipients = DB::table('users')
            ->where('id', '<>', $user->id)
            ->where('blood_type', $row->blood_type)
            ->where('governorate_id', $row->governorate_id)
            ->where('is_available', true)
            ->where('notifications_enabled', true)
            ->limit(Validation::MAX_NOTIFY_RECIPIENTS)
            ->pluck('id')
            ->all();

        if (!empty($recipients)) {
            $params = [
                'key' => 'new_request',
                'bloodType' => $row->blood_type,
                'bagsNeeded' => (int) $row->bags_needed,
                'hospitalName' => $row->hospital_name,
                'urgent' => $row->urgency === 'critical',
                'governorateId' => $row->governorate_id,
                'districtId' => $row->district_id,
            ];
            $ar = $this->notifications->render($params, 'ar');
            $this->notifications->notify($recipients, [
                'type' => 'new_request',
                'postId' => (int) $row->id,
                'params' => $params,
                'title' => $ar['title'],
                'body' => $ar['body'],
            ]);
        }

        return response()->json($this->getOne($id, (int) $user->id), 201);
    }

    public function show(Request $request, string $id)
    {
        $user = $request->attributes->get('auth_user');
        $row = $this->requireRequest($id);
        return response()->json($this->getOne((int) $row->id, (int) $user->id));
    }

    public function update(Request $request, string $id)
    {
        $user = $request->attributes->get('auth_user');
        $row = $this->requireRequest($id);
        if ((int) $row->author_id !== (int) $user->id) {
            throw ApiException::forbidden('not your request');
        }
        if ($row->status !== 'open') {
            throw ApiException::conflict('request is closed');
        }

        $body = $request->all();
        $data = $this->buildWriteData($body, $row);
        if (empty($data)) {
            throw ApiException::validation('nothing to update');
        }
        $data['updated_at'] = now();

        $activeDonorIds = DB::transaction(function () use ($row, $data, $body) {
            DB::table('posts')->where('id', $row->id)->update($data);
            $active = DB::table('pledges')
                ->where('post_id', $row->id)
                ->where('status', 'on_the_way')
                ->pluck('donor_id')
                ->all();
            if (($body['status'] ?? null) === 'cancelled') {
                DB::table('pledges')->where('post_id', $row->id)->where('status', 'on_the_way')->update([
                    'status' => 'cancelled',
                    'updated_at' => now(),
                ]);
            }
            return $active;
        });

        $newStatus = $body['status'] ?? null;
        if (in_array($newStatus, ['fulfilled', 'cancelled'], true) && !empty($activeDonorIds)) {
            $key = $newStatus === 'fulfilled' ? 'request_fulfilled' : 'request_cancelled';
            $params = [
                'key' => $key,
                'bloodType' => $row->blood_type,
                'hospitalName' => $row->hospital_name,
            ];
            $ar = $this->notifications->render($params, 'ar');
            $this->notifications->notify($activeDonorIds, [
                'type' => 'request_status',
                'postId' => (int) $row->id,
                'params' => $params,
                'title' => $ar['title'],
                'body' => $ar['body'],
            ]);
        }

        return response()->json($this->getOne((int) $row->id, (int) $user->id));
    }

    public function destroy(Request $request, string $id)
    {
        $user = $request->attributes->get('auth_user');
        $row = $this->requireRequest($id);
        if ((int) $row->author_id !== (int) $user->id) {
            throw ApiException::forbidden('not your request');
        }

        DB::transaction(function () use ($row) {
            DB::table('notifications')->where('post_id', $row->id)->delete();
            DB::table('reports')->where('post_id', $row->id)->delete();
            DB::table('pledges')->where('post_id', $row->id)->delete();
            DB::table('request_followups')->where('post_id', $row->id)->delete();
            DB::table('posts')->where('id', $row->id)->delete();
        });

        return response()->json(['ok' => true]);
    }

    public function pledges(Request $request, string $id)
    {
        $user = $request->attributes->get('auth_user');
        $row = $this->requireRequest($id);
        if ((int) $row->author_id !== (int) $user->id) {
            throw ApiException::forbidden('not your request');
        }

        $base = DB::table('pledges as pl')
            ->join('users as u', 'u.id', '=', 'pl.donor_id')
            ->where('pl.post_id', $row->id)
            ->orderByDesc('pl.updated_at');

        $format = fn ($list) => collect($list)->map(fn ($p) => [
            'donorId' => (int) $p->donor_id,
            'donorName' => $p->name,
            // A cancelled pledge no longer exposes the donor's phone.
            'donorPhone' => $p->status === 'cancelled' ? null : $p->phone,
            'bloodType' => $p->blood_type,
            'status' => $p->status,
            'createdAt' => Validation::iso($p->created_at),
            'updatedAt' => Validation::iso($p->updated_at),
            'donatedAt' => Validation::iso($p->donated_at ?? null), 
        ])->all();

        if (!Pagination::wantsPage($request)) {
            return response()->json($format($base->get(['pl.*', 'u.name', 'u.phone', 'u.blood_type'])));
        }

        $page = Pagination::parsePage($request);
        $total = (int) (clone $base)->count();
        $rows = (clone $base)->offset($page['offset'])->limit($page['limit'] + 1)->get(['pl.*', 'u.name', 'u.phone', 'u.blood_type'])->all();
        $paged = Pagination::toPaged($rows, $page, $total);
        $paged['items'] = $format($paged['items']);
        return response()->json($paged);
    }

    public function pledge(Request $request, string $id)
    {
        $user = $request->attributes->get('auth_user');
        $row = $this->requireRequest($id);

        if ((int) $row->author_id === (int) $user->id) {
            throw ApiException::forbidden('cannot pledge to your own request');
        }
        if (Serializers::effectiveStatus($row) !== 'open') {
            throw ApiException::conflict('request is not open');
        }
        // Cooldown is advisory: after donating the donor is set
        // unavailable, but turning availability back on early is their
        // own responsibility (the app warns them first).
        if (empty($user->is_available)) {
            throw ApiException::conflict('not available to donate');
        }

        DB::transaction(function () use ($row, $user) {
            $existing = DB::table('pledges')->where('post_id', $row->id)->where('donor_id', $user->id)->first();
            if ($existing && $existing->status !== 'cancelled') {
                throw ApiException::conflict('already pledged');
            }
            // Anti-harvesting caps: a genuine donor never needs more than
            // 10 simultaneous active pledges or 20 new pledges a day, but
            // bulk phone-number collection hits both quickly.
            $active = DB::table('pledges')
                ->where('donor_id', $user->id)
                ->where('status', 'on_the_way')
                ->where('post_id', '<>', $row->id)
                ->count();
            if ($active >= 10) {
                throw new ApiException('too many active pledges', 429);
            }
            if (!$existing) {
                $today = DB::table('pledges')
                    ->where('donor_id', $user->id)
                    ->where('created_at', '>=', now()->startOfDay())
                    ->count();
                if ($today >= 20) {
                    throw new ApiException('too many pledges today', 429);
                }
            }
            if ($existing) {
                DB::table('pledges')->where('post_id', $row->id)->where('donor_id', $user->id)->update([
                    'status' => 'on_the_way',
                    'updated_at' => now(),
                ]);
            } else {
                DB::table('pledges')->insert([
                    'post_id' => $row->id,
                    'donor_id' => $user->id,
                    'status' => 'on_the_way',
                    'show_in_ticker' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        $params = [
            'key' => 'pledge',
            'actorName' => $user->name,
            'bloodType' => $row->blood_type,
            'hospitalName' => $row->hospital_name,
        ];
        $ar = $this->notifications->render($params, 'ar');
        $this->notifications->notify([(int) $row->author_id], [
            'type' => 'pledge',
            'postId' => (int) $row->id,
            'params' => $params,
            'title' => $ar['title'],
            'body' => $ar['body'],
        ]);

        return response()->json($this->getOne((int) $row->id, (int) $user->id), 201);
    }

    public function changePledge(Request $request, string $id)
    {
        $user = $request->attributes->get('auth_user');
        $row = $this->requireRequest($id);
        $status = $request->input('status');
        if (!in_array($status, ['donated', 'cancelled'], true)) {
            throw ApiException::validation('status must be donated or cancelled');
        }

        $showInTicker = $request->input('showInTicker');
        if ($showInTicker !== null && !is_bool($showInTicker)) {
            throw ApiException::validation('invalid showInTicker');
        }

        $update = [
            'status' => $status,
            'updated_at' => now(),
            'donated_at' => $status === 'donated' ? now() : null,
        ];
        if ($showInTicker !== null) {
            $update['show_in_ticker'] = $showInTicker;
        }

        $fulfilledNow = false;
        $otherDonorIds = [];
        $alreadyDone = false;
        DB::transaction(function () use ($row, $user, $status, $update, &$fulfilledNow, &$otherDonorIds, &$alreadyDone) {
            $changed = DB::table('pledges')
                ->where('post_id', $row->id)
                ->where('donor_id', $user->id)
                ->where('status', 'on_the_way')
                ->update($update);

            if (!$changed) {
                // Idempotent: repeating the same final state (double tap,
                // retry) is a success, not an error.
                $existing = DB::table('pledges')
                    ->where('post_id', $row->id)
                    ->where('donor_id', $user->id)
                    ->first();
                if ($existing && $existing->status === $status) {
                    $alreadyDone = true;
                    return;
                }
                throw ApiException::conflict('no active pledge');
            } 

            if ($status !== 'donated') {
                return;
            }

            // One reported donation = one bag. Cap at what the request
            // needs; reaching it closes the request and frees the other
            // pledged donors instead of leaving them hanging.
            $post = DB::table('posts')->where('id', $row->id)->lockForUpdate()->first();
            $needed = (int) ($post->bags_needed ?? 0);
            $collected = (int) $post->bags_collected + 1;
            if ($needed > 0) {
                $collected = min($collected, $needed);
            }
            $postUpdate = ['bags_collected' => $collected, 'updated_at' => now()];
            if ($needed > 0 && $collected >= $needed && $post->status === 'open') {
                $postUpdate['status'] = 'fulfilled';
                $fulfilledNow = true;
            }
            DB::table('posts')->where('id', $row->id)->update($postUpdate);

            if ($fulfilledNow) {
                $otherDonorIds = DB::table('pledges')
                    ->where('post_id', $row->id)
                    ->where('status', 'on_the_way')
                    ->pluck('donor_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
                DB::table('pledges')
                    ->where('post_id', $row->id)
                    ->where('status', 'on_the_way')
                    ->update(['status' => 'cancelled', 'updated_at' => now()]);
            }

            // The donor's own record: count it, stamp it, and pause their
            // availability until they turn it back on in the profile.
            // NB: users has no updated_at column (see core migration);
            // writing it here made every donated confirmation fail.
            DB::table('users')->where('id', $user->id)->update([
                'donations_count' => DB::raw('donations_count + 1'),
                'last_donation_at' => now(),
                'is_available' => false,
            ]);
        });

        if ($alreadyDone) {
            return response()->json($this->getOne((int) $row->id, (int) $user->id));
        }

        if ($status === 'donated') {
            $params = [
                'key' => 'pledge_update', 
                'actorName' => $user->name,
                'bloodType' => $row->blood_type,
            ];
            $ar = $this->notifications->render($params, 'ar');
            $this->notifications->notify([(int) $row->author_id], [
                'type' => 'pledge_update',
                'postId' => (int) $row->id,
                'params' => $params,
                'title' => $ar['title'],
                'body' => $ar['body'],
            ]);
            if ($fulfilledNow && !empty($otherDonorIds)) {
                $params = [
                    'key' => 'request_fulfilled',
                    'bloodType' => $row->blood_type,
                    'hospitalName' => $row->hospital_name,
                ];
                $ar = $this->notifications->render($params, 'ar');
                $this->notifications->notify($otherDonorIds, [
                    'type' => 'request_status',
                    'postId' => (int) $row->id,
                    'params' => $params,
                    'title' => $ar['title'],
                    'body' => $ar['body'],
                ]);
            }
            $this->ticker->invalidate();
        } else {
            $params = [
                'key' => 'pledge_cancelled',
                'actorName' => $user->name,
                'bloodType' => $row->blood_type,
                'hospitalName' => $row->hospital_name,
            ];
            $ar = $this->notifications->render($params, 'ar');
            $this->notifications->notify([(int) $row->author_id], [
                'type' => 'pledge_cancelled',
                'postId' => (int) $row->id,
                'params' => $params,
                'title' => $ar['title'],
                'body' => $ar['body'],
            ]);
        }

        return response()->json($this->getOne((int) $row->id, (int) $user->id));
    }

    private function buildWriteData(array $body, ?object $current): array
    {
        $out = [];
        $hospitalId = array_key_exists('hospitalId', $body) ? $body['hospitalId'] : ($current->hospital_id ?? null);
        $hospital = null;
        if ($hospitalId !== null) {
            if (!is_int($hospitalId) && !ctype_digit((string) $hospitalId)) {
                throw ApiException::validation('invalid hospitalId');
            }
            $hospital = DB::table('hospitals')->where('id', (int) $hospitalId)->first();
            if (array_key_exists('hospitalId', $body) && $hospitalId && (!$hospital || !$hospital->is_active)) {
                throw ApiException::validation('unknown hospitalId');
            }
        }

        if (array_key_exists('bloodType', $body) || !$current) {
            $bt = $body['bloodType'] ?? null;
            if (!is_string($bt) || !in_array($bt, Validation::BLOOD_TYPES, true)) {
                throw ApiException::validation('invalid bloodType');
            }
            $out['blood_type'] = $bt;
        }

        if (array_key_exists('bagsNeeded', $body) || !$current) {
            $bn = $body['bagsNeeded'] ?? null;
            if (!is_int($bn) || $bn < 1 || $bn > Validation::MAX_BAGS) {
                throw ApiException::validation('bagsNeeded must be 1-20');
            }
            if ($current && $bn < (int) $current->bags_collected) {
                throw ApiException::validation('bagsNeeded is below bags already collected');
            }
            $out['bags_needed'] = $bn;
        }

        if (array_key_exists('bagsCollected', $body)) {
            $bc = $body['bagsCollected'];
            $maxNeeded = $out['bags_needed'] ?? (int) ($current->bags_needed ?? 0);
            if (!is_int($bc) || $bc < 0 || $bc > $maxNeeded) {
                throw ApiException::validation('bagsCollected must be between 0 and bagsNeeded');
            }
            $out['bags_collected'] = $bc;
        }

        if (array_key_exists('hospitalId', $body)) {
            $out['hospital_id'] = $hospitalId !== null ? (int) $hospitalId : null;
        }
        if (array_key_exists('hospitalName', $body)) {
            $hn = is_string($body['hospitalName']) ? trim($body['hospitalName']) : '';
            if ($hn !== '') {
                $out['hospital_name'] = $hn;
                if (!array_key_exists('hospitalId', $body) && $current && $current->hospital_id) {
                    $out['hospital_id'] = null;
                }
            }
        }
        if (!empty($body['hospitalId']) && $hospital) {
            $out['hospital_name'] = $hospital->name_ar;
        }
        if (!$current && empty($out['hospital_name'])) {
            throw ApiException::validation('hospitalName or hospitalId is required');
        }

        if (!$current || array_key_exists('governorateId', $body) || array_key_exists('districtId', $body)) {
            $g = array_key_exists('governorateId', $body) ? ($body['governorateId'] ?: null) : ($current->governorate_id ?? null);
            $d = array_key_exists('districtId', $body)
                ? ($body['districtId'] ?: null)
                : (array_key_exists('governorateId', $body) ? null : ($current->district_id ?? null));
            if (!$g) {
                throw ApiException::validation('governorateId is required');
            }
            if ($err = $this->locations->validate($g, $d)) {
                throw ApiException::validation($err);
            }
            $out['governorate_id'] = $g;
            $out['district_id'] = $d;
        }

        $gov = $out['governorate_id'] ?? ($current->governorate_id ?? null);
        if (array_key_exists('districtIds', $body)) {
            $targets = is_array($body['districtIds']) ? array_values(array_unique($body['districtIds'])) : [];
            foreach ($targets as $dId) {
                if ($err = $this->locations->validate($gov, $dId)) {
                    throw ApiException::validation($err);
                }
            }
            $out['district_ids'] = !empty($targets) ? json_encode($targets) : null;
        } elseif (array_key_exists('districtId', $body)) {
            $out['district_ids'] = $body['districtId'] ? json_encode([$body['districtId']]) : null;
        }

        $finalHospId = array_key_exists('hospital_id', $out) ? $out['hospital_id'] : ($current->hospital_id ?? null);
        if ($finalHospId && $hospital && $hospital->governorate_id !== $gov) {
            throw ApiException::validation('hospital is not in this governorate');
        }

        if (array_key_exists('urgency', $body) || !$current) {
            $u = $body['urgency'] ?? null;
            if (!is_string($u) || !in_array($u, Validation::URGENCIES, true)) {
                throw ApiException::validation('invalid urgency');
            }
            $out['urgency'] = $u;
        }

        if (array_key_exists('deadline', $body)) {
            if ($body['deadline'] === null) {
                $out['deadline'] = null;
            } else {
                try {
                    $out['deadline'] = Carbon::parse($body['deadline']);
                } catch (\Throwable) {
                    throw ApiException::validation('invalid deadline');
                }
            }
        }

        $urgency = $out['urgency'] ?? ($current->urgency ?? null);
        $deadline = array_key_exists('deadline', $out) ? $out['deadline'] : ($current->deadline ?? null);
        if ($urgency === 'scheduled' && !$deadline) {
            throw ApiException::validation('deadline is required when urgency is scheduled');
        }
        if (!$current && !empty($out['deadline']) && Carbon::parse($out['deadline'])->lt(now()->subMinutes(5))) {
            throw ApiException::validation('deadline is in the past');
        }

        if (array_key_exists('contactPhone', $body) || !$current) {
            $cp = Validation::normalizePhone($body['contactPhone'] ?? null);
            if (!$cp) {
                throw ApiException::validation('invalid contactPhone');
            }
            $out['contact_phone'] = $cp;
        }

        if (array_key_exists('notes', $body)) {
            $out['notes'] = is_string($body['notes']) && trim($body['notes']) !== '' ? trim($body['notes']) : null;
        }

        if (array_key_exists('status', $body)) {
            if (!in_array($body['status'], ['fulfilled', 'cancelled'], true)) {
                throw ApiException::validation('status can only be cancelled or fulfilled');
            }
            $out['status'] = $body['status'];
        }

        return $out;
    }

    private function requireRequest(string $id): object
    {
        if (!preg_match('/^\d+$/', $id)) {
            throw ApiException::notFound('request not found');
        }
        $row = DB::table('posts')->where('id', (int) $id)->where('type', 'blood_request')->first();
        if (!$row) {
            throw ApiException::notFound('request not found');
        }
        return $row;
    }

    private function getOne(int $id, int $viewerId): array
    {
        $row = DB::table('posts')->where('id', $id)->first();
        return $this->decorate([$row], $viewerId)[0];
    }

    private function decorate(array $rows, int $viewerId): array
    {
        if (empty($rows)) {
            return [];
        }
        $postIds = array_map(fn ($r) => (int) $r->id, $rows);
        $authorIds = array_values(array_unique(array_map(fn ($r) => (int) $r->author_id, $rows)));
        $hospitalIds = array_values(array_unique(array_filter(array_map(fn ($r) => $r->hospital_id ? (int) $r->hospital_id : null, $rows))));

        $authors = DB::table('users')->whereIn('id', $authorIds)->pluck('name', 'id');
        $pledges = DB::table('pledges')->whereIn('post_id', $postIds)->get();
        $hospitals = !empty($hospitalIds) ? DB::table('hospitals')->whereIn('id', $hospitalIds)->get()->keyBy('id') : collect();

        $counts = [];
        $myPledgeMap = [];
        $myPledgeDates = [];
        foreach ($pledges as $pl) {
            $pid = (int) $pl->post_id;
            $counts[$pid][$pl->status] = ($counts[$pid][$pl->status] ?? 0) + 1;
            if ((int) $pl->donor_id === $viewerId) {
                $myPledgeMap[$pid] = $pl->status;
                $myPledgeDates[$pid] = [
                    'pledgedAt' => $pl->created_at ?? null,
                    'donatedAt' => $pl->donated_at ?? null,
                ];
            }
        }

        return array_map(function ($row) use ($authors, $counts, $myPledgeMap, $myPledgeDates, $hospitals, $viewerId) {
            $row->author_name = $authors[$row->author_id] ?? '';
            $hosp = $row->hospital_id ? $hospitals->get($row->hospital_id) : null;
            return Serializers::requestOut(
                $row,
                $viewerId,
                $counts,
                $myPledgeMap[(int) $row->id] ?? null,
                $hosp,
                $this->locations,
                $myPledgeDates[(int) $row->id] ?? null
            );
        }, $rows);
    }
}
