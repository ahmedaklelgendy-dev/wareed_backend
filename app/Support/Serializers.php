<?php

namespace App\Support;

use App\Services\LocationsService;
use Carbon\Carbon;

class Serializers
{
    public static function dataCredit(?string $source): ?string
    {
        return ($source && stripos($source, 'openstreetmap') !== false) ? 'openstreetmap' : null;
    }

    /**
     * User shape shown to OTHER users (pledges, posts, ticker, ...).
     * Never includes email. Use ownUser() for the authenticated
     * user's own profile/auth responses.
     */
    public static function publicUser(object $u, LocationsService $locations, bool $includeEmail = false): array
    {
        $out = array_merge([
            'id' => (int) $u->id,
            'name' => $u->name,
            // Never expose a guest's synthetic phone identifier.
            'phone' => !empty($u->is_guest) ? '' : $u->phone,
            'bloodType' => $u->blood_type,
            'governorateId' => $u->governorate_id,
            'districtId' => $u->district_id,
        ], $locations->describe($u->governorate_id, $u->district_id), [
            'isGuest' => (bool) ($u->is_guest ?? false),
            'isAvailable' => (bool) $u->is_available,
            'notificationsEnabled' => (bool) $u->notifications_enabled,
            'lastDonationAt' => Validation::iso($u->last_donation_at ?? null),
            'nextDonationAt' => Validation::iso(Validation::nextDonationAt($u->last_donation_at ?? null)),
            'donationCooldownDays' => Validation::DONATION_COOLDOWN_DAYS, 
            'donationsCount' => (int) $u->donations_count,
            'avatarUrl' => $u->avatar_url ?? null,
            'createdAt' => Validation::iso($u->created_at ?? null),
        ]);
        if ($includeEmail) {
            $out['email'] = $u->email ?? null;
        }
        return $out;
    }

    /** Own profile / auth response: publicUser plus the user's email. */
    public static function ownUser(object $u, LocationsService $locations): array
    {
        return self::publicUser($u, $locations, true);
    }

    public static function effectiveStatus(object $p): string
    {
        if ($p->status === 'open' && !empty($p->deadline) && Carbon::parse($p->deadline)->lte(now())) {
            return 'expired';
        }
        return (string) $p->status;
    }

    public static function requestOut(
        object $p,
        int $viewerId,
        array $counts,
        ?string $myPledge,
        ?object $hospital,
        LocationsService $locations,
        ?array $myPledgeDates = null
    ): array {
        $isAuthor = (int) $p->author_id === $viewerId;
        $contactVisible = $isAuthor || ($myPledge !== null && in_array($myPledge, ['on_the_way', 'donated'], true));
        $c = $counts[(int) $p->id] ?? [];

        $rawDistrictIds = $p->district_ids ?? null;
        if (is_string($rawDistrictIds)) {
            $decoded = json_decode($rawDistrictIds, true);
            $districtIds = is_array($decoded) ? $decoded : null;
        } elseif (is_array($rawDistrictIds)) {
            $districtIds = $rawDistrictIds;
        } else {
            $districtIds = $p->district_id ? [$p->district_id] : null;
        }

        $districts = array_map(
            fn ($id) => $locations->describe($p->governorate_id, $id)['district'],
            $districtIds ?? []
        );

        return array_merge([
            'id' => (int) $p->id,
            'authorId' => (int) $p->author_id,
            'authorName' => $p->author_name ?? '',
            'isMine' => $isAuthor,
            'bloodType' => $p->blood_type,
            'bagsNeeded' => $p->bags_needed !== null ? (int) $p->bags_needed : null,
            'bagsCollected' => (int) $p->bags_collected,
            'onTheWayCount' => (int) ($c['on_the_way'] ?? 0),
            'selfReportedDonatedCount' => (int) ($c['donated'] ?? 0),
            'hospitalName' => $p->hospital_name,
            'hospitalId' => $p->hospital_id !== null ? (int) $p->hospital_id : null,
            'hospitalLocation' => $hospital ? [
                'latitude' => (float) $hospital->latitude,
                'longitude' => (float) $hospital->longitude,
                'isVerified' => $hospital->verified_at !== null,
                'dataCredit' => self::dataCredit($hospital->source ?? null),
            ] : null,
            'governorateId' => $p->governorate_id,
            'districtId' => $p->district_id,
            'districtIds' => $districtIds,
            'districts' => $districts,
        ], $locations->describe($p->governorate_id, $p->district_id), [
            'urgency' => $p->urgency,
            'deadline' => Validation::iso($p->deadline ?? null),
            'notes' => $p->notes,
            'status' => self::effectiveStatus($p),
            'isVerified' => (bool) $p->is_verified,
            'contactVisible' => $contactVisible,
            'contactPhone' => $contactVisible ? $p->contact_phone : null,
            'myPledgeStatus' => $myPledge,
            'myPledgedAt' => Validation::iso($myPledgeDates['pledgedAt'] ?? null),
            'myDonatedAt' => Validation::iso($myPledgeDates['donatedAt'] ?? null), 
            'createdAt' => Validation::iso($p->created_at ?? null),
        ]);
    }

    public static function postOut(object $p, ?int $viewerId = null, array $counts = [], array $mine = []): array
    {
        $c = $counts[(int) $p->id] ?? [];
        return [
            'id' => (int) $p->id,
            'authorId' => (int) $p->author_id,
            'authorName' => $p->author_name ?? '',
            'isMine' => $viewerId !== null && (int) $p->author_id === $viewerId,
            'text' => $p->text,
            'likes' => (int) ($c['like'] ?? 0),
            'dislikes' => (int) ($c['dislike'] ?? 0),
            'myReaction' => $mine[(int) $p->id] ?? null,
            'createdAt' => Validation::iso($p->created_at ?? null),
        ];
    }
}
