<?php

namespace App\Http\Controllers;

use App\Services\AppConfigService;
use App\Services\LocationsService;
use App\Services\NotificationsService;
use App\Services\SecurityService;
use App\Services\TickerService;
use App\Services\UploadService;
use App\Support\ApiException;
use App\Support\Messages;
use App\Support\Pagination;
use App\Support\Validation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminController
{
    public function __construct(
        private readonly SecurityService $security,
        private readonly AppConfigService $appConfig,
        private readonly LocationsService $locations,
        private readonly TickerService $ticker,
        private readonly NotificationsService $notifications,
        private readonly UploadService $upload,
        private readonly DonationsController $donationsController,
        private readonly ContentController $contentController
    ) {}

    public function login(Request $request)
    {
        $identifier = trim((string) ($request->input('identifier') ?? $request->input('phone') ?? $request->input('username') ?? ''));
        $password = (string) ($request->input('password') ?? '');
        if ($identifier === '' || $password === '') {
            throw ApiException::unauthorized('invalid credentials');
        }

        // Fail closed: no default admin credentials. Username login only
        // works when both values are configured on the server.
        $adminUser = trim((string) config('wareed.admin_username'));
        $adminPass = (string) config('wareed.admin_password');
        if ($adminUser !== '' && $adminPass !== '') {
            $userOk = hash_equals($adminUser, $identifier);
            $passOk = hash_equals($adminPass, $password);
            if ($userOk && $passOk) {
                return response()->json([
                    'token' => $this->security->signAdminToken($adminUser),
                    'name' => $adminUser,
                ]);
            }
        } elseif (empty(config('wareed.admin_user_ids'))) {
            // No admin login method is configured at all.
            throw new ApiException('server misconfigured', 503);
        }

        $phone = Validation::normalizePhone($identifier);
        if (!$phone) {
            throw ApiException::unauthorized('invalid credentials');
        }
        $user = DB::table('users')->where('phone', $phone)->first();
        if (!$user || !$this->security->isAdminUserId((int) $user->id) || !$this->security->verifyPassword($password, (string) $user->password_hash)) {
            throw ApiException::unauthorized('invalid credentials');
        }

        return response()->json([
            'token' => $this->security->signToken((int) $user->id, (int) $user->token_version),
            'name' => $user->name,
        ]);
    }

    public function profile(Request $request)
    {
        $admin = $request->attributes->get('auth_admin');
        return response()->json(['name' => $admin['name'] ?? 'admin']);
    }

    public function stats()
    {
        return response()->json([
            'users' => (int) DB::table('users')->where('is_guest', false)->count(),
            'guests' => (int) DB::table('users')->where('is_guest', true)->count(),
            'open' => (int) DB::table('posts')->where('type', 'blood_request')->where('status', 'open')->count(),
            'fulfilled' => (int) DB::table('posts')->where('type', 'blood_request')->where('status', 'fulfilled')->count(),
            'posts' => (int) DB::table('posts')->where('type', 'normal')->count(),
        ]);
    }

    public function getAppConfig()
    {
        return response()->json($this->appConfig->get());
    }

    public function updateAppConfig(Request $request)
    {
        return response()->json($this->appConfig->update($request->all()));
    }

    public function getTickerSettings()
    {
        return response()->json($this->ticker->getSettings());
    }

    public function updateTickerSettings(Request $request)
    {
        $body = $request->all();
        if (!array_key_exists('enabled', $body) && !array_key_exists('limit', $body) && !array_key_exists('source', $body) && !array_key_exists('sources', $body) && !array_key_exists('period', $body)) {
            throw ApiException::validation('nothing to update');
        }
        if (array_key_exists('limit', $body) && $body['limit'] !== null && $body['limit'] !== '' && (!is_numeric($body['limit']) || (int) $body['limit'] < 0)) {
            throw ApiException::validation('invalid ticker limit');
        }
        if (array_key_exists('source', $body) && TickerService::parseSources($body['source']) === null) {
            throw ApiException::validation('invalid ticker source');
        }
        if (array_key_exists('sources', $body) && TickerService::parseSources($body['sources']) === null) {
            throw ApiException::validation('invalid ticker source');
        }
        if (array_key_exists('period', $body) && TickerService::parsePeriod($body['period']) === null) {
            throw ApiException::validation('invalid ticker period');
        }
        return response()->json($this->ticker->updateSettings($body));
    }

    public function listGovernorates()
    {
        return response()->json(['items' => $this->locations->adminListGovernorates()]);
    }

    public function createGovernorate(Request $request)
    {
        return response()->json($this->locations->createGovernorate($request->all()), 201);
    }

    public function updateGovernorate(Request $request, string $id)
    {
        return response()->json($this->locations->updateGovernorate($id, $request->all()));
    }

    public function deleteGovernorate(string $id)
    {
        return response()->json($this->locations->deleteGovernorate($id));
    }

    public function listDistricts(string $id)
    {
        return response()->json(['items' => $this->locations->listDistricts($id)]);
    }

    public function createDistrict(Request $request)
    {
        return response()->json($this->locations->createDistrict($request->all()), 201);
    }

    public function updateDistrict(Request $request, string $id)
    {
        return response()->json($this->locations->updateDistrict($id, $request->all()));
    }

    public function deleteDistrict(string $id)
    {
        return response()->json($this->locations->deleteDistrict($id));
    }

    public function listHospitals(Request $request)
    {
        $govId = $request->query('governorateId');
        $distId = $request->query('districtId');
        $rows = DB::table('hospitals')
            ->when(is_string($govId) && $govId !== '', fn ($q) => $q->where('governorate_id', $govId))
            ->when(is_string($distId) && $distId !== '', fn ($q) => $q->where('district_id', $distId))
            ->orderBy('name_ar')
            ->get();
        return response()->json(['items' => $rows->map(fn ($h) => HospitalsController::format($h))->all()]);
    }

    public function createHospital(Request $request)
    {
        $b = $request->all();
        if ($err = $this->locations->validate($b['governorateId'] ?? null, $b['districtId'] ?? null)) {
            throw ApiException::validation($err);
        }
        $id = DB::table('hospitals')->insertGetId([
            'name_ar' => trim((string) ($b['nameAr'] ?? '')),
            'name_en' => !empty($b['nameEn']) ? trim((string) $b['nameEn']) : null,
            'governorate_id' => $b['governorateId'],
            'district_id' => $b['districtId'] ?? null,
            'latitude' => (float) ($b['latitude'] ?? 0),
            'longitude' => (float) ($b['longitude'] ?? 0),
            'source' => 'admin',
            'is_active' => (bool) ($b['isActive'] ?? true),
            'verified_at' => ($b['verified'] ?? true) ? now() : null,
            'created_at' => now(),
        ]);
        return response()->json(HospitalsController::format(DB::table('hospitals')->where('id', $id)->first()), 201);
    }

    public function updateHospital(Request $request, string $id)
    {
        $hid = Validation::parseId($id);
        if (!DB::table('hospitals')->where('id', $hid)->exists()) {
            throw ApiException::notFound('unknown hospitalId');
        }
        $b = $request->all();
        DB::table('hospitals')->where('id', $hid)->update([
            'name_ar' => trim((string) ($b['nameAr'] ?? '')),
            'name_en' => !empty($b['nameEn']) ? trim((string) $b['nameEn']) : null,
            'governorate_id' => $b['governorateId'],
            'district_id' => $b['districtId'] ?? null,
            'latitude' => (float) ($b['latitude'] ?? 0),
            'longitude' => (float) ($b['longitude'] ?? 0),
            'is_active' => (bool) ($b['isActive'] ?? true),
            'verified_at' => ($b['verified'] ?? true) ? now() : null,
        ]);
        return response()->json(HospitalsController::format(DB::table('hospitals')->where('id', $hid)->first()));
    }

    public function deleteHospital(string $id)
    {
        $hid = Validation::parseId($id);
        if (!DB::table('hospitals')->where('id', $hid)->delete()) {
            throw ApiException::notFound('unknown hospitalId');
        }
        return response()->json(['ok' => true]);
    }

    public function deleteUser(string $id)
    {
        $uid = Validation::parseId($id);
        if (!DB::table('users')->where('id', $uid)->exists()) {
            throw ApiException::notFound('unknown user');
        }
        ProfileController::deleteUserCascade($uid);
        return response()->json(['ok' => true]);
    }

    public function readContent(string $slug)
    {
        return response()->json($this->contentController->readDoc($slug));
    }

    public function saveContent(Request $request, string $slug)
    {
        $this->contentController->readDoc($slug);
        $doc = $request->all();
        $version = now()->utc()->format('Y-m-d\TH:i:s.v\Z');
        DB::table('content_documents')->updateOrInsert(
            ['slug' => $slug],
            ['document' => json_encode($doc, JSON_UNESCAPED_UNICODE), 'version' => $version, 'updated_at' => now()]
        );
        return response()->json(['slug' => $slug, 'document' => $doc, 'version' => $version]);
    }

    public function listDonations(Request $request)
    {
        $lang = Messages::langOf($request);
        $res = $this->donationsController->index($request)->getData(true);
        foreach ($res['items'] as &$item) {
            $item['receipts'] = DB::table('donation_receipts')
                ->where('donation_id', $item['id'])
                ->orderByDesc('id')
                ->get()
                ->map(fn ($r) => [
                    'id' => (int) $r->id,
                    'imageUrl' => $r->image_url,
                    'createdAt' => Validation::iso($r->created_at),
                ])->all();
        }
        return response()->json($res);
    }

    public function createDonation(Request $request)
    {
        $b = $request->all();
        foreach (['goalAmount', 'collectedAmount', 'donorsCount'] as $field) {
            if (array_key_exists($field, $b) && $b[$field] !== null
                && (!is_numeric($b[$field]) || (float) $b[$field] < 0)) {
                throw ApiException::validation('invalid ' . $field);
            }
        }
        $lang = Messages::langOf($request);
        $id = DB::table('donation_cases')->insertGetId([
            'title' => trim((string) ($b['title'] ?? '')),
            'description' => trim((string) ($b['description'] ?? '')),
            'hospital_name' => trim((string) ($b['hospitalName'] ?? '')),
            'governorate_id' => $b['governorateId'] ?? null,
            'image_url' => $b['imageUrl'] ?? null,
            'report_image_url' => $b['reportImageUrl'] ?? null,
            'goal_amount' => (int) ($b['goalAmount'] ?? 0),
            'collected_amount' => (int) ($b['collectedAmount'] ?? 0),
            'donors_count' => (int) ($b['donorsCount'] ?? 0),
            'transfer_type' => $b['transferType'] ?? 'bank',
            'transfer_label' => $b['transferLabel'] ?? null,
            'transfer_number' => $b['transferNumber'] ?? null,
            'show_in_ticker' => (bool) ($b['showInTicker'] ?? true),
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $row = DB::table('donation_cases')->where('id', $id)->first();
        $this->ticker->invalidate();

        $userIds = DB::table('users')->where('notifications_enabled', true)->limit(Validation::MAX_NOTIFY_RECIPIENTS)->pluck('id')->all();
        if (!empty($userIds)) {
            $this->notifications->notify($userIds, [
                'type' => 'new_donation',
                'postId' => null,
                'params' => ['key' => 'new_donation', 'donationTitle' => $row->title, 'hospitalName' => $row->hospital_name],
                'title' => 'حالة تبرع جديدة: ' . $row->title,
                'body' => $row->hospital_name . '. افتح صفحة التبرعات للتفاصيل.',
            ]);
        }

        return response()->json($this->donationsController->formatDonation($row, $lang), 201);
    }

    public function showDonation(Request $request, string $id)
    {
        $lang = Messages::langOf($request);
        $did = Validation::parseId($id);
        $row = DB::table('donation_cases')->where('id', $did)->first();
        if (!$row) {
            throw ApiException::notFound('donation not found');
        }
        $updates = DB::table('donation_updates')->where('case_id', $did)->orderByDesc('id')->get()
            ->map(fn ($u) => ['id' => (int) $u->id, 'text' => $u->text, 'createdAt' => Validation::iso($u->created_at)])->all();
        return response()->json(array_merge($this->donationsController->formatDonation($row, $lang), [
            'myReceipt' => null,
            'updates' => $updates,
        ]));
    }

    public function updateDonation(Request $request, string $id)
    {
        $did = Validation::parseId($id);
        $prev = DB::table('donation_cases')->where('id', $did)->first();
        if (!$prev) {
            throw ApiException::notFound('donation not found');
        }
        $b = $request->all();
        $data = ['updated_at' => now()];
        $map = [
            'title' => 'title', 'description' => 'description', 'hospitalName' => 'hospital_name',
            'governorateId' => 'governorate_id', 'imageUrl' => 'image_url', 'reportImageUrl' => 'report_image_url',
            'goalAmount' => 'goal_amount', 'collectedAmount' => 'collected_amount', 'donorsCount' => 'donors_count',
            'transferType' => 'transfer_type', 'transferLabel' => 'transfer_label', 'transferNumber' => 'transfer_number',
            'showInTicker' => 'show_in_ticker', 'status' => 'status',
        ];
        foreach (['goalAmount', 'collectedAmount', 'donorsCount'] as $field) {
            if (array_key_exists($field, $b)
                && (!is_numeric($b[$field]) || (float) $b[$field] < 0)) {
                throw ApiException::validation('invalid ' . $field);
            }
        }
        if (array_key_exists('status', $b) && !in_array($b['status'], ['active', 'completed'], true)) {
            throw ApiException::validation('invalid status');
        }
        foreach ($map as $in => $col) {
            if (array_key_exists($in, $b)) {
                $data[$col] = in_array($in, ['goalAmount', 'collectedAmount', 'donorsCount'], true)
                    ? (int) $b[$in]
                    : $b[$in];
            }
        }
        if (($b['status'] ?? null) === 'completed' && $prev->completed_at === null) {
            $data['completed_at'] = now();
        }
        DB::table('donation_cases')->where('id', $did)->update($data);
        $this->ticker->invalidate();
        return response()->json($this->donationsController->formatDonation(DB::table('donation_cases')->where('id', $did)->first(), Messages::langOf($request)));
    }

    public function deleteDonation(string $id)
    {
        $did = Validation::parseId($id);
        if (!DB::table('donation_cases')->where('id', $did)->delete()) {
            throw ApiException::notFound('donation not found');
        }
        $this->ticker->invalidate();
        return response()->json(['ok' => true]);
    }

    public function addDonationUpdate(Request $request, string $id)
    {
        $did = Validation::parseId($id);
        if (!DB::table('donation_cases')->where('id', $did)->exists()) {
            throw ApiException::notFound('donation not found');
        }
        $text = is_string($request->input('text')) ? trim($request->input('text')) : '';
        if ($text === '') {
            throw ApiException::validation('invalid update text');
        }
        $uid = DB::table('donation_updates')->insertGetId([
            'case_id' => $did,
            'text' => $text,
            'created_at' => now(),
        ]);
        $row = DB::table('donation_updates')->where('id', $uid)->first();
        return response()->json(['id' => (int) $row->id, 'text' => $row->text, 'createdAt' => Validation::iso($row->created_at)], 201);
    }

    public function contactUnreadCount()
    {
        $unread = (int) DB::table('contact_messages')->where('is_read', false)->count();
        $latest = DB::table('contact_messages')->where('is_read', false)->orderByDesc('created_at')->first(['id', 'name', 'message']);
        return response()->json([
            'unread' => $unread,
            'latest' => $latest ? ['id' => (int) $latest->id, 'name' => $latest->name, 'message' => $latest->message] : null,
        ]);
    }

    public function listContacts(Request $request)
    {
        $status = (string) $request->query('status', 'all');
        $search = trim((string) $request->query('search', ''));
        $query = DB::table('contact_messages')->orderByDesc('created_at');
        if (in_array($status, ['open', 'replied', 'closed'], true)) {
            $query->where('status', $status);
        }
        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('message', 'like', $like)->orWhere('phone', 'like', $like));
        }
        return response()->json([
            'items' => $query->get()->map(fn ($r) => ContactController::format($r))->all(),
            'unreadCount' => (int) DB::table('contact_messages')->where('is_read', false)->count(),
        ]);
    }

    public function markContactRead(string $id)
    {
        $cid = Validation::parseId($id);
        if (!DB::table('contact_messages')->where('id', $cid)->exists()) {
            throw ApiException::notFound('contact message not found');
        }
        DB::table('contact_messages')->where('id', $cid)->update(['is_read' => true]);
        return response()->json(ContactController::format(DB::table('contact_messages')->where('id', $cid)->first()));
    }

    public function replyContact(Request $request, string $id)
    {
        $cid = Validation::parseId($id);
        $existing = DB::table('contact_messages')->where('id', $cid)->first();
        if (!$existing) {
            throw ApiException::notFound('contact message not found');
        }
        $reply = is_string($request->input('reply')) ? trim($request->input('reply')) : '';
        if ($reply === '') {
            throw ApiException::validation('invalid reply');
        }
        $status = in_array($request->input('status'), ['replied', 'closed'], true) ? $request->input('status') : 'replied';

        DB::table('contact_messages')->where('id', $cid)->update([
            'admin_reply' => $reply,
            'status' => $status,
            'is_read' => true,
            'replied_at' => now(),
        ]);
        $row = DB::table('contact_messages')->where('id', $cid)->first();

        if ($row->user_id) {
            $preview = mb_substr($reply, 0, 180);
            $this->notifications->notify([(int) $row->user_id], [
                'type' => 'contact_reply',
                'postId' => null,
                'params' => ['key' => 'contact_reply', 'replyPreview' => $preview],
                'title' => 'رد على رسالتك',
                'body' => $preview ?: 'تم الرد على رسالة اتصل بنا الخاصة بك.',
            ]);
        }

        return response()->json(ContactController::format($row));
    }

    public function listKind(Request $request, string $kind)
    {
        $limit = min(max((int) $request->query('limit', 25) ?: 25, 1), 100);
        $page = Pagination::parsePageNumber($request->query('page'));
        $hasPage = $request->query->has('page');
        $before = $request->query('before');
        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', 'all');
        $govId = $request->query('governorateId');

        if ($kind === 'users') {
            $base = DB::table('users')->where('is_guest', false);
            if ($search !== '') {
                $like = '%' . $search . '%';
                $base->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('phone', 'like', $like));
            }
        } else {
            $base = DB::table('posts as p')
                ->leftJoin('users as u', 'u.id', '=', 'p.author_id')
                ->where('p.type', $kind === 'requests' ? 'blood_request' : 'normal')
                ->select('p.*', 'u.name as author_name');
            if ($kind === 'requests' && in_array($status, ['open', 'fulfilled', 'cancelled'], true)) {
                $base->where('p.status', $status);
            }
            if ($kind === 'requests' && is_string($govId) && $govId !== '') {
                $base->where('p.governorate_id', $govId);
            }
            if ($search !== '') {
                $like = '%' . $search . '%';
                $base->where(fn ($q) => $q->where('p.hospital_name', 'like', $like)->orWhere('p.text', 'like', $like)->orWhere('u.name', 'like', $like));
            }
        }

        $total = (int) (clone $base)->count();
        $idCol = $kind === 'users' ? 'id' : 'p.id';
        $query = (clone $base)->orderByDesc($idCol);
        if ($before !== null && is_numeric($before)) {
            $query->where($idCol, '<', (int) $before);
        } elseif ($hasPage) {
            $query->offset(($page - 1) * $limit);
        }
        $rows = $query->limit($limit + 1)->get()->all();
        $hasMore = count($rows) > $limit;
        $sliced = array_slice($rows, 0, $limit);

        $items = array_map(function ($row) {
            $arr = (array) $row;
            unset($arr['password_hash'], $arr['fcm_token']);
            $loc = $this->locations->describe($row->governorate_id ?? null, $row->district_id ?? null);
            $arr['governorate_name'] = $loc['governorate']['ar'] ?? null;
            $arr['district_name'] = $loc['district']['ar'] ?? null;
            return $arr;
        }, $sliced);

        return response()->json([
            'items' => $items,
            'nextBefore' => $hasMore ? (int) end($items)['id'] : null,
            'pagination' => Pagination::pageMeta($total, $page, $limit),
        ]);
    }

    public function serveUpload(string $filename)
    {
        $safe = basename($filename);
        $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        $ext = strtolower(pathinfo($safe, PATHINFO_EXTENSION));
        $path = $this->upload->dir() . DIRECTORY_SEPARATOR . $safe;
        if (!isset($types[$ext]) || !is_file($path)) {
            throw ApiException::notFound('route not found');
        }
        return response()->file($path, [
            'Content-Type' => $types[$ext],
            'Content-Disposition' => 'inline; filename="' . $safe . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
