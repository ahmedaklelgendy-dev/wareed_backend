<?php

namespace App\Http\Controllers;

use App\Services\LocationsService;
use App\Services\NotificationsService;
use App\Services\SecurityService;
use App\Services\UploadService;
use App\Support\ApiException;
use App\Support\Pagination;
use App\Support\Serializers;
use App\Support\Validation;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProfileController
{
    public function __construct(
        private readonly SecurityService $security,
        private readonly LocationsService $locations,
        private readonly NotificationsService $notifications,
        private readonly UploadService $upload
    ) {}

    public function show(Request $request)
    {
        $user = $request->attributes->get('auth_user');
        return response()->json(array_merge(
            Serializers::publicUser($user, $this->locations),
            ['unreadNotifications' => $this->notifications->unread((int) $user->id)]
        ));
    }

    public function update(Request $request)
    {
        $user = $request->attributes->get('auth_user');
        $body = $request->all();
        $data = [];

        if (array_key_exists('name', $body)) {
            if (!is_string($body['name']) || trim($body['name']) === '') {
                throw ApiException::validation('invalid name');
            }
            $data['name'] = trim($body['name']);
        }
        if (array_key_exists('phone', $body)) {
            $phone = Validation::normalizePhone($body['phone']);
            if (!$phone) {
                throw ApiException::validation('invalid phone number');
            }
            $data['phone'] = $phone;
        }
        if (array_key_exists('bloodType', $body)) {
            if (!is_string($body['bloodType']) || !in_array($body['bloodType'], Validation::BLOOD_TYPES, true)) {
                throw ApiException::validation('invalid bloodType');
            }
            $data['blood_type'] = $body['bloodType'];
        }
        if (array_key_exists('governorateId', $body) || array_key_exists('districtId', $body)) {
            $g = array_key_exists('governorateId', $body) ? ($body['governorateId'] ?: null) : $user->governorate_id;
            $d = array_key_exists('districtId', $body)
                ? ($body['districtId'] ?: null)
                : (array_key_exists('governorateId', $body) ? null : $user->district_id);
            if ($err = $this->locations->validate($g, $d)) {
                throw ApiException::validation($err);
            }
            $data['governorate_id'] = $g;
            $data['district_id'] = $d;
        }
        if (array_key_exists('isAvailable', $body)) {
            if (!is_bool($body['isAvailable'])) {
                throw ApiException::validation('invalid isAvailable');
            }
            $data['is_available'] = $body['isAvailable'];
        }
        if (array_key_exists('notificationsEnabled', $body)) {
            if (!is_bool($body['notificationsEnabled'])) {
                throw ApiException::validation('invalid notificationsEnabled');
            }
            $data['notifications_enabled'] = $body['notificationsEnabled'];
        }
        if (array_key_exists('lastDonationAt', $body)) {
            $data['last_donation_at'] = $body['lastDonationAt'] === null ? null : Carbon::parse($body['lastDonationAt']);
        }
        if (array_key_exists('donationsCount', $body)) {
            if (!is_int($body['donationsCount']) || $body['donationsCount'] < 0) {
                throw ApiException::validation('invalid donationsCount');
            }
            $data['donations_count'] = $body['donationsCount'];
        }

        if (empty($data)) {
            throw ApiException::validation('nothing to update');
        }

        if (isset($data['phone']) && DB::table('users')->where('phone', $data['phone'])->where('id', '<>', $user->id)->exists()) {
            throw ApiException::conflict('phone already registered');
        }

        DB::table('users')->where('id', $user->id)->update($data);
        $updated = DB::table('users')->where('id', $user->id)->first();
        return response()->json(Serializers::publicUser($updated, $this->locations));
    }

    public function updateFcmToken(Request $request)
    {
        $user = $request->attributes->get('auth_user');
        $token = $request->input('fcmToken');
        if ($token !== null && (!is_string($token) || trim($token) === '')) {
            throw ApiException::validation('invalid fcmToken');
        }
        $clean = $token === null ? null : trim($token);

        DB::transaction(function () use ($user, $clean) {
            if ($clean !== null) {
                DB::table('users')->where('fcm_token', $clean)->where('id', '<>', $user->id)->update(['fcm_token' => null]);
            }
            DB::table('users')->where('id', $user->id)->update(['fcm_token' => $clean]);
        });

        $updated = DB::table('users')->where('id', $user->id)->first();
        return response()->json(Serializers::publicUser($updated, $this->locations));
    }

    public function updateAvatar(Request $request)
    {
        $user = $request->attributes->get('auth_user');
        $dataUrl = $request->input('dataUrl');
        if (!is_string($dataUrl) || trim($dataUrl) === '') {
            throw ApiException::validation('invalid image');
        }
        $saved = $this->upload->save($dataUrl);
        DB::table('users')->where('id', $user->id)->update(['avatar_url' => $saved['url']]);
        $updated = DB::table('users')->where('id', $user->id)->first();
        return response()->json(Serializers::publicUser($updated, $this->locations));
    }

    public function removeAvatar(Request $request)
    {
        $user = $request->attributes->get('auth_user');
        DB::table('users')->where('id', $user->id)->update(['avatar_url' => null]);
        $updated = DB::table('users')->where('id', $user->id)->first();
        return response()->json(Serializers::publicUser($updated, $this->locations));
    }

    public function changePassword(Request $request)
    {
        $user = $request->attributes->get('auth_user');
        $current = (string) ($request->input('currentPassword') ?? '');
        $newPassword = $request->input('newPassword');

        if (!is_string($newPassword) || strlen($newPassword) < 8) {
            throw ApiException::validation('password must be at least 8 characters');
        }
        if (!$this->security->verifyPassword($current, (string) $user->password_hash)) {
            throw ApiException::unauthorized('wrong current password');
        }

        $changed = DB::transaction(function () use ($user, $newPassword) {
            $updated = DB::table('users')
                ->where('id', $user->id)
                ->where('token_version', $user->token_version)
                ->update([
                    'password_hash' => $this->security->hashPassword($newPassword),
                    'token_version' => DB::raw('token_version + 1'),
                ]);
            if (!$updated) {
                return false;
            }
            DB::table('password_resets')->where('user_id', $user->id)->update(['used' => true]);
            return true;
        });

        if (!$changed) {
            throw ApiException::unauthorized('session expired');
        }
        return response()->json(['ok' => true]);
    }

    public function donations(Request $request)
    {
        $user = $request->attributes->get('auth_user');
        $base = DB::table('pledges as pl')
            ->join('posts as p', 'p.id', '=', 'pl.post_id')
            ->where('pl.donor_id', $user->id)
            ->where('pl.status', 'donated')
            ->where('p.type', 'blood_request');

        $format = fn ($rows) => collect($rows)->map(fn ($row) => array_merge([
            'requestId' => (int) $row->id,
            'selfReported' => true,
            'donatedAt' => Validation::iso($row->donated_at),
            'bloodType' => $row->blood_type,
            'hospitalName' => $row->hospital_name,
        ], $this->locations->describe($row->governorate_id, $row->district_id)))->all();

        if (!Pagination::wantsPage($request)) {
            $rows = (clone $base)->orderByDesc('pl.updated_at')->get([
                'p.id', 'pl.updated_at as donated_at', 'p.blood_type', 'p.hospital_name', 'p.governorate_id', 'p.district_id',
            ]);
            return response()->json($format($rows));
        }

        $page = Pagination::parsePage($request);
        $total = (int) (clone $base)->count();
        $rows = (clone $base)->orderByDesc('pl.updated_at')->offset($page['offset'])->limit($page['limit'] + 1)->get([
            'p.id', 'pl.updated_at as donated_at', 'p.blood_type', 'p.hospital_name', 'p.governorate_id', 'p.district_id',
        ])->all();
        $paged = Pagination::toPaged($rows, $page, $total);
        $paged['items'] = $format($paged['items']);
        return response()->json($paged);
    }

    public function destroy(Request $request)
    {
        $user = $request->attributes->get('auth_user');
        self::deleteUserCascade((int) $user->id);
        return response()->json(['ok' => true]);
    }

    public static function deleteUserCascade(int $userId): void
    {
        DB::transaction(function () use ($userId) {
            DB::table('notifications')->where('user_id', $userId)->delete();
            DB::table('reports')->where('reporter_id', $userId)->delete();
            DB::table('pledges')->where('donor_id', $userId)->delete();
            DB::table('post_reactions')->where('user_id', $userId)->delete();
            DB::table('password_resets')->where('user_id', $userId)->delete();

            $ownedPostIds = DB::table('posts')->where('author_id', $userId)->pluck('id')->all();
            if (!empty($ownedPostIds)) {
                DB::table('notifications')->whereIn('post_id', $ownedPostIds)->delete();
                DB::table('reports')->whereIn('post_id', $ownedPostIds)->delete();
                DB::table('pledges')->whereIn('post_id', $ownedPostIds)->delete();
                DB::table('post_reactions')->whereIn('post_id', $ownedPostIds)->delete();
                DB::table('request_followups')->whereIn('post_id', $ownedPostIds)->delete();
                DB::table('posts')->whereIn('id', $ownedPostIds)->delete();
            }

            DB::table('users')->where('id', $userId)->delete();
        });
    }
}
