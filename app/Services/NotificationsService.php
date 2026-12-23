<?php

namespace App\Services;

use App\Support\Pagination;
use App\Support\Validation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NotificationsService
{
    public function __construct(
        private readonly PushService $push,
        private readonly LocationsService $locations
    ) {}

    public function notify(array $userIds, array $message): void
    {
        $ids = array_values(array_unique(array_map('intval', $userIds)));
        if (empty($ids)) {
            return;
        }

        $now = now();
        $rows = array_map(fn (int $uid) => [
            'user_id' => $uid,
            'type' => $message['type'],
            'post_id' => $message['postId'] ?? null,
            'title' => $message['title'],
            'body' => $message['body'],
            'params' => isset($message['params']) ? json_encode($message['params'], JSON_UNESCAPED_UNICODE) : null,
            'created_at' => $now,
        ], $ids);

        DB::table('notifications')->insert($rows);

        $tokens = DB::table('users')
            ->whereIn('id', $ids)
            ->whereNotNull('fcm_token')
            ->where('fcm_token', '<>', '')
            ->where('notifications_enabled', true)
            ->pluck('fcm_token')
            ->all();

        if (empty($tokens)) {
            return;
        }

        $dead = $this->push->send($tokens, $message['title'], $message['body'], [
            'type' => $message['type'],
            'postId' => $message['postId'] ?? '',
        ]);

        if (!empty($dead)) {
            DB::table('users')->whereIn('fcm_token', $dead)->update(['fcm_token' => null]);
        }
    }

    public function list(int $userId, Request $request, string $lang = 'ar'): array
    {
        $limit = min(max((int) $request->query('limit', 20) ?: 20, 1), 50);
        $page = Pagination::parsePageNumber($request->query('page'));
        $before = $request->query('before');
        $hasPage = $request->query->has('page');

        $query = DB::table('notifications')->where('user_id', $userId)->orderByDesc('id');
        if ($before !== null && is_numeric($before)) {
            $query->where('id', '<', (int) $before);
        } elseif ($hasPage) {
            $query->offset(($page - 1) * $limit);
        }

        $rows = $query->limit($limit)->get();
        $unreadCount = $this->unread($userId);
        $total = (int) DB::table('notifications')->where('user_id', $userId)->count();

        $items = $rows->map(function ($n) use ($lang) {
            $params = is_string($n->params) ? json_decode($n->params, true) : (is_array($n->params) ? $n->params : null);
            $rendered = is_array($params) && isset($params['key'])
                ? $this->render($params, $lang)
                : ['title' => $n->title, 'body' => $n->body];

            return [
                'id' => (int) $n->id,
                'type' => $n->type,
                'postId' => $n->post_id !== null ? (int) $n->post_id : null,
                'title' => $rendered['title'],
                'body' => $rendered['body'],
                'read' => $n->read_at !== null,
                'createdAt' => Validation::iso($n->created_at),
            ];
        })->all();

        $last = $rows->last();
        return [
            'items' => $items,
            'unreadCount' => $unreadCount,
            'nextBefore' => $rows->count() === $limit && $last ? (int) $last->id : null,
            'pagination' => Pagination::pageMeta($total, $page, $limit),
        ];
    }

    public function markRead(int $userId, ?array $ids, bool $all): array
    {
        $q = DB::table('notifications')->where('user_id', $userId)->whereNull('read_at');
        if (!$all && !empty($ids)) {
            $q->whereIn('id', array_map('intval', $ids));
        }
        $q->update(['read_at' => now()]);
        return ['ok' => true];
    }

    public function unread(int $userId): int
    {
        return (int) DB::table('notifications')->where('user_id', $userId)->whereNull('read_at')->count();
    }

    public function render(array $p, string $lang): array
    {
        $ar = $lang === 'ar';
        $area = $this->locations->describe($p['governorateId'] ?? null, $p['districtId'] ?? null);
        $where = ($area['district'][$lang] ?? null) ?: ($area['governorate'][$lang] ?? '') ?: '';

        return match ($p['key'] ?? '') {
            'new_request' => [
                'title' => $ar
                    ? (!empty($p['urgent']) ? 'عاجل: ' : '') . 'محتاجين متبرع ' . ($p['bloodType'] ?? '') . ($where ? ' في ' . $where : '')
                    : (!empty($p['urgent']) ? 'Urgent: ' : '') . 'Donor needed ' . ($p['bloodType'] ?? '') . ($where ? ' in ' . $where : ''),
                'body' => $ar
                    ? ($p['bagsNeeded'] ?? '') . ' أكياس · ' . ($p['hospitalName'] ?? '') . '. وصلك لأن فصيلتك مطابقة وانت متاح للتبرع في محافظتك.'
                    : ($p['bagsNeeded'] ?? '') . ' bags · ' . ($p['hospitalName'] ?? '') . '. You got this because your blood type matches and you are available to donate in your governorate.',
            ],
            'pledge' => [
                'title' => $ar ? 'حد هيتبرع لطلبك' : 'Someone will donate to your request',
                'body' => $ar
                    ? ($p['actorName'] ?? '') . ' ضغط «هتبرع» على طلبك (' . ($p['bloodType'] ?? '') . ' · ' . ($p['hospitalName'] ?? '') . ').'
                    : ($p['actorName'] ?? '') . ' tapped "I will donate" on your request (' . ($p['bloodType'] ?? '') . ' · ' . ($p['hospitalName'] ?? '') . ').',
            ],
            'pledge_update' => [
                'title' => $ar ? 'متبرع سجّل إنه تبرّع' : 'A donor reported a donation',
                'body' => $ar
                    ? ($p['actorName'] ?? '') . ' سجّل بنفسه إنه تبرّع لطلبك (' . ($p['bloodType'] ?? '') . '). ده إقرار منه ومش متحقق منه.'
                    : ($p['actorName'] ?? '') . ' reported that they donated for your request (' . ($p['bloodType'] ?? '') . '). This is self-reported and not verified.',
            ],
            'pledge_cancelled' => [
                'title' => $ar ? 'متبرع لغى تعهده' : 'A donor cancelled their pledge',
                'body' => $ar
                    ? ($p['actorName'] ?? '') . ' لغى تعهده على طلبك (' . ($p['bloodType'] ?? '') . ' · ' . ($p['hospitalName'] ?? '') . ').'
                    : ($p['actorName'] ?? '') . ' cancelled their pledge on your request (' . ($p['bloodType'] ?? '') . ' · ' . ($p['hospitalName'] ?? '') . ').',
            ],
            'request_fulfilled' => [
                'title' => $ar ? 'الطلب اتقفل' : 'Request closed',
                'body' => $ar
                    ? 'صاحب الطلب سجّل إن الطلب (' . ($p['bloodType'] ?? '') . ' · ' . ($p['hospitalName'] ?? '') . ') اتغطى. شكرًا لتعهدك.'
                    : 'The requester marked the request (' . ($p['bloodType'] ?? '') . ' · ' . ($p['hospitalName'] ?? '') . ') as fulfilled. Thank you for pledging.',
            ],
            'new_donation' => [
                'title' => $ar
                    ? 'حالة تبرع جديدة: ' . ($p['donationTitle'] ?? '')
                    : 'New donation case: ' . ($p['donationTitle'] ?? ''),
                'body' => $ar
                    ? ($p['hospitalName'] ?? '') . '. افتح تبويب «تبرعات» لمعرفة التفاصيل.'
                    : ($p['hospitalName'] ?? '') . '. Open the Donations tab for details.',
            ],
            'contact_reply' => [
                'title' => $ar ? 'رد على رسالتك' : 'Reply to your message',
                'body' => !empty($p['replyPreview'])
                    ? (string) $p['replyPreview']
                    : ($ar ? 'تم الرد على رسالة اتصل بنا الخاصة بك.' : 'Support replied to your Contact Us message.'),
            ],
            'request_cancelled' => [
                'title' => $ar ? 'الطلب اتلغى' : 'Request cancelled',
                'body' => $ar
                    ? 'صاحب الطلب لغى الطلب (' . ($p['bloodType'] ?? '') . ' · ' . ($p['hospitalName'] ?? '') . ').'
                    : 'The requester cancelled the request (' . ($p['bloodType'] ?? '') . ' · ' . ($p['hospitalName'] ?? '') . ').',
            ],
            default => ['title' => '', 'body' => ''],
        };
    }
}
