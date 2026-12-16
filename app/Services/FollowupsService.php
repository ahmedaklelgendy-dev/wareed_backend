<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class FollowupsService
{
    public const MAX_REMINDERS = 3;
    public const MIN_GAP_HOURS = 24;
    public const REPORTED_AFTER_HOURS = 12;
    public const IDLE_AFTER_HOURS = 24;

    public function __construct(private readonly NotificationsService $notifications) {}

    public function run(): int
    {
        $now = now();
        $sent = 0;

        $states = DB::table('request_followups')->get()->keyBy('post_id');
        $openRequests = DB::table('posts as p')
            ->leftJoin('pledges as pl', fn ($j) => $j->on('pl.post_id', '=', 'p.id')->where('pl.status', '=', 'donated')->whereNull('pl.confirmed_at'))
            ->where('p.type', 'blood_request')
            ->where('p.status', 'open')
            ->groupBy('p.id', 'p.author_id', 'p.blood_type', 'p.hospital_name', 'p.bags_needed', 'p.bags_collected', 'p.deadline', 'p.created_at', 'p.updated_at')
            ->selectRaw('p.id, p.author_id, p.blood_type, p.hospital_name, p.bags_needed, p.bags_collected, p.deadline, p.created_at, p.updated_at, count(pl.donor_id) as reported, min(pl.updated_at) as oldest_reported')
            ->get();

        foreach ($openRequests as $c) {
            $state = $states->get($c->id);
            $reminderCount = $state ? (int) $state->reminder_count : 0;
            if ($reminderCount >= self::MAX_REMINDERS) {
                continue;
            }
            if ($state && $state->last_reminded_at && Carbon::parse($state->last_reminded_at)->diffInSeconds($now) < self::MIN_GAP_HOURS * 3600) {
                continue;
            }

            $base = $c->blood_type . ' · ' . $c->hospital_name;
            $remaining = (int) $c->bags_needed - (int) $c->bags_collected;
            $reported = (int) $c->reported;
            $idleSince = Carbon::parse($c->updated_at ?? $c->created_at);
            $message = null;

            if ($c->deadline && Carbon::parse($c->deadline)->lte($now)) {
                $message = [
                    'type' => 'request_status',
                    'postId' => (int) $c->id,
                    'title' => 'طلبك عدّى ميعاده',
                    'body' => "طلب ({$base}) عدّى ميعاده ولسه مفتوح. اقفله لو خلص أو عدّل الميعاد لو لسه محتاج.",
                ];
            } elseif ($remaining <= 0) {
                $message = [
                    'type' => 'request_status',
                    'postId' => (int) $c->id,
                    'title' => 'العدد المطلوب اكتمل',
                    'body' => "طلب ({$base}) عدده اكتمل ولسه مفتوح. اقفله عشان يبطل يظهر للناس.",
                ];
            } elseif ($reported > 0 && $c->oldest_reported && Carbon::parse($c->oldest_reported)->diffInSeconds($now) >= self::REPORTED_AFTER_HOURS * 3600) {
                $message = [
                    'type' => 'pledge_update',
                    'postId' => (int) $c->id,
                    'title' => "{$reported} متبرع سجّلوا تبرعهم",
                    'body' => "ده إقرار منهم ومش متحقق منه. لو استلمت الدم، حدّث عدد الأكياس بنفسك، وباقي {$remaining} من {$c->bags_needed} ({$base}).",
                ];
            } elseif ($idleSince->diffInSeconds($now) >= self::IDLE_AFTER_HOURS * 3600) {
                $message = [
                    'type' => 'request_status',
                    'postId' => (int) $c->id,
                    'title' => 'لسه محتاج متبرعين؟',
                    'body' => "طلب ({$base}) باقي فيه {$remaining} من {$c->bags_needed}. حدّث عدد الأكياس أو اقفل الطلب لو اتغطى.",
                ];
            }

            if (!$message) {
                continue;
            }

            DB::table('request_followups')->updateOrInsert(
                ['post_id' => $c->id],
                ['reminder_count' => $reminderCount + 1, 'last_reminded_at' => $now]
            );
            $this->notifications->notify([(int) $c->author_id], $message);
            $sent++;
        }

        return $sent;
    }
}
