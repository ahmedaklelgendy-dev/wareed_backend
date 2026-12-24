<?php

namespace App\Console\Commands;

use App\Services\SecurityService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Replaces the seeded demo content with a richer, fresh set: deletes the
 * old demo users and everything they made (plus seeded donation cases),
 * then inserts new demo data dated relative to now, so deadlines and the
 * ticker are current whenever it runs. Real users, hospitals, locations
 * and content documents are never touched.
 *
 * Dry-run by default: prints what would be deleted. Pass --force to run.
 */
class RefreshDemoData extends Command
{
    protected $signature = 'wareed:refresh-demo {--force : Actually delete and reseed (default is a dry-run report)}';

    protected $description = 'Delete old demo data and seed a richer fresh set (dry-run unless --force)';

    private const DEMO_PHONES = [
        '01012345678', '01123456789', '01234567890',
        '01545678901', '01098765432', '01187654321',
        '01055512345', '01155523456', '01255534567',
        '01555545678', '01055556789', '01155567890',
    ];

    private const DEMO_CASE_TITLES = [
        'مساهمة في عملية قسطرة قلب لطفل',
        'توفير جلسات غسيل كلوي لـ 5 حالات',
        'تجهيز بنك دم مصغّر — حملة الشتاء',
        'عملية زراعة كبد لشاب من المنصورة',
        'أجهزة تنفس صناعي لقسم الأطفال',
        'كفالة جلسات كيماوي لمرضى الأورام',
    ];

    public function handle(): int
    {
        $demoUserIds = DB::table('users')->whereIn('phone', self::DEMO_PHONES)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        $demoPostIds = empty($demoUserIds) ? [] : DB::table('posts')
            ->whereIn('author_id', $demoUserIds)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        $demoCaseIds = Schema::hasTable('donation_cases')
            ? DB::table('donation_cases')->whereIn('title', self::DEMO_CASE_TITLES)
                ->pluck('id')->map(fn ($id) => (int) $id)->all()
            : [];

        $this->info('Old demo users: ' . count($demoUserIds)
            . ', their requests/posts: ' . count($demoPostIds)
            . ', seeded donation cases: ' . count($demoCaseIds));
        $this->info('Kept untouched: real users ('
            . (DB::table('users')->count() - count($demoUserIds))
            . '), hospitals, locations, content.');

        if (!$this->option('force')) {
            $this->warn('Dry-run only. Re-run with --force to delete and reseed.');
            return self::SUCCESS;
        }

        DB::transaction(function () use ($demoUserIds, $demoPostIds, $demoCaseIds) {
            $this->purge($demoUserIds, $demoPostIds, $demoCaseIds);
            $this->seed();
        });

        $this->info('Demo data refreshed.');
        return self::SUCCESS;
    }

    private function purge(array $userIds, array $postIds, array $caseIds): void
    {
        if (!empty($caseIds)) {
            if (Schema::hasTable('donation_receipts')) {
                DB::table('donation_receipts')->whereIn('donation_id', $caseIds)->delete();
            }
            if (Schema::hasTable('donation_updates')) {
                DB::table('donation_updates')->whereIn('case_id', $caseIds)->delete();
            }
            DB::table('donation_cases')->whereIn('id', $caseIds)->delete();
        }
        foreach (['notifications', 'pledges', 'post_reactions', 'reports', 'request_followups'] as $table) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            DB::table($table)->where(function ($w) use ($userIds, $postIds, $table) {
                if (!empty($postIds)) {
                    $w->orWhereIn('post_id', $postIds);
                }
                $userColumn = match ($table) {
                    'notifications', 'post_reactions' => 'user_id',
                    'pledges' => 'donor_id',
                    'reports' => 'reporter_id',
                    default => null,
                };
                if ($userColumn !== null && !empty($userIds) && Schema::hasColumn($table, $userColumn)) {
                    $w->orWhereIn($userColumn, $userIds);
                }
            })->delete();
        }
        if (!empty($postIds)) {
            DB::table('posts')->whereIn('id', $postIds)->delete();
        }
        if (Schema::hasTable('contact_messages')) {
            DB::table('contact_messages')->whereIn('phone', self::DEMO_PHONES)->delete();
        }
        if (Schema::hasTable('donation_receipts') && !empty($userIds)) {
            DB::table('donation_receipts')->whereIn('user_id', $userIds)->delete();
        }
        if (Schema::hasTable('password_reset_otps')) {
            $demoEmails = array_map(fn ($i) => 'demo' . $i . '@example.com', range(1, count(self::DEMO_PHONES)));
            DB::table('password_reset_otps')->whereIn('email', $demoEmails)->delete();
        }
        if (!empty($userIds)) {
            DB::table('users')->whereIn('id', $userIds)->delete();
        }
    }

    private function seed(): void
    {
        $pw = app(SecurityService::class)->hashPassword('12345678');
        $hasDonatedAt = Schema::hasColumn('pledges', 'donated_at');
        $hasEmail = Schema::hasColumn('users', 'email');
        $demoUsers = [
            ['أحمد ياسر', '01012345678', 'O+', 'EG01', 'EG0126', 4, 75],
            ['سارة محمود', '01123456789', 'A+', 'EG01', 'EG0104', 2, 90],
            ['محمد حسن', '01234567890', 'B+', 'EG21', 'EG2103', 5, 120],
            ['نور الدين علي', '01545678901', 'O-', 'EG02', 'EG0203', 7, 65],
            ['مريم طارق', '01098765432', 'AB+', 'EG12', 'EG1201', 1, 200],
            ['كريم عبد الله', '01187654321', 'A-', 'EG01', 'EG0128', 3, 80],
            ['هبة سامي', '01055512345', 'B-', 'EG21', null, 0, null],
            ['عمر فاروق', '01155523456', 'O+', 'EG01', null, 6, 70],
            ['دينا وليد', '01255534567', 'AB-', 'EG02', null, 2, 95],
            ['يوسف ناصر', '01555545678', 'A+', 'EG12', null, 0, null],
            ['فاطمة الزهراء', '01055556789', 'O-', 'EG01', null, 8, 62],
            ['حسن الشاذلي', '01155567890', 'B+', 'EG21', null, 3, 110],
        ];
        $u = [];
        foreach ($demoUsers as $i => [$name, $phone, $blood, $gov, $district, $count, $lastDays]) {
            $row = [
                'name' => $name, 'phone' => $phone, 'password_hash' => $pw,
                'token_version' => 0, 'blood_type' => $blood,
                'governorate_id' => $gov, 'district_id' => $district,
                'is_available' => true, 'notifications_enabled' => true,
                'donations_count' => $count,
                'last_donation_at' => $lastDays === null ? null : now()->subDays($lastDays),
                'created_at' => now()->subDays(30 - $i),
            ];
            if ($hasEmail) {
                $row['email'] = 'demo' . ($i + 1) . '@example.com';
            }
            $u[] = DB::table('users')->insertGetId($row);
        }
        $hospital = fn (string $gov, int $skip = 0) => DB::table('hospitals')
            ->where('governorate_id', $gov)->skip($skip)->first();
        $requests = [
            [1, 'O+', 3, 1, 'EG01', 'EG0103', 'critical', 10, 'حالة طارئة في قسم الجراحة، برجاء التواصل قبل التوجه للمستشفى.', true, 2, 'open'],
            [2, 'A+', 2, 0, 'EG01', 'EG0122', 'within_24h', 20, 'عملية قلب مفتوح غداً صباحاً.', true, 5, 'open'],
            [3, 'O-', 4, 1, 'EG02', 'EG0203', 'critical', 8, 'فصيلة نادرة مطلوبة بشكل عاجل في العناية المركزة.', true, 1, 'open'],
            [4, 'B+', 2, 0, 'EG12', 'EG1201', 'scheduled', 72, 'موعد العملية يوم الخميس القادم.', false, 9, 'open'],
            [6, 'B-', 3, 2, 'EG21', null, 'critical', 6, 'نزيف بعد ولادة قيصرية، محتاجين متبرعين بسرعة.', true, 3, 'open'],
            [8, 'AB-', 1, 0, 'EG02', null, 'within_24h', 18, 'فصيلة نادرة، عملية مفصل صناعي بكرة.', false, 7, 'open'],
            [9, 'A+', 5, 2, 'EG12', null, 'within_24h', 24, 'حادث طريق، المريض في العناية ومحتاج أكياس إضافية.', true, 4, 'open'],
            [11, 'B+', 2, 1, 'EG21', null, 'scheduled', 96, 'عملية مجدولة الأسبوع الجاي، التبرع في أي يوم قبلها.', false, 12, 'open'],
            [7, 'O+', 2, 0, 'EG01', null, 'critical', 5, 'طفل في الحضانة محتاج نقل دم عاجل.', true, 1, 'open'],
            [0, 'A-', 2, 2, 'EG21', 'EG2103', 'within_24h', -6, 'تم تغطية العدد بالكامل الحمد لله، شكراً لكل المتبرعين.', true, 48, 'fulfilled'],
        ];
        $r = [];
        foreach ($requests as $i => [$author, $blood, $needed, $collected, $gov, $district, $urgency, $deadlineH, $notes, $verified, $createdH, $status]) {
            $h = $hospital($gov, $i % 2);
            $r[] = DB::table('posts')->insertGetId([
                'author_id' => $u[$author], 'type' => 'blood_request',
                'blood_type' => $blood, 'bags_needed' => $needed,
                'bags_collected' => $collected, 'hospital_id' => $h?->id,
                'hospital_name' => $h?->name_ar ?? 'مستشفى عام',
                'governorate_id' => $gov, 'district_id' => $district,
                'district_ids' => $district ? json_encode([$district]) : null,
                'urgency' => $urgency, 'deadline' => now()->addHours($deadlineH),
                'contact_phone' => $demoUsers[$author][1], 'notes' => $notes,
                'status' => $status, 'is_verified' => $verified,
                'created_at' => now()->subHours($createdH),
            ]);
        }
        $pledges = [
            [0, 0, 'on_the_way', 1], [0, 5, 'donated', 1], [2, 10, 'donated', 1],
            [4, 2, 'donated', 2], [4, 11, 'donated', 2], [4, 7, 'on_the_way', 1],
            [6, 1, 'donated', 3], [6, 9, 'donated', 2], [6, 0, 'on_the_way', 1],
            [7, 2, 'donated', 5], [8, 7, 'on_the_way', 1], [8, 10, 'on_the_way', 1],
            [1, 7, 'on_the_way', 2], [9, 2, 'donated', 30], [9, 5, 'donated', 28],
        ];
        foreach ($pledges as [$req, $donor, $status, $hoursAgo]) {
            $row = [
                'post_id' => $r[$req], 'donor_id' => $u[$donor], 'status' => $status,
                'show_in_ticker' => true,
                'created_at' => now()->subHours($hoursAgo + 1),
                'updated_at' => now()->subHours($hoursAgo),
            ];
            if ($hasDonatedAt) {
                $row['donated_at'] = $status === 'donated' ? now()->subHours($hoursAgo) : null;
            }
            DB::table('pledges')->insert($row);
        }
        $texts = [
            'الحمد لله تبرعت اليوم في قصر العيني والموضوع أخد أقل من ربع ساعة، ربنا يشفي كل مريض ❤️',
            'تذكير مهم: اشرب مياه كويس وكل وجبة خفيفة قبل التبرع بالدم بساعتين.',
            'شكراً لكل شخص استجاب لطلب والدي الأسبوع اللي فات، ربنا يجعله في ميزان حسناتكم.',
            'هل في حملة تبرع بالدم قريبة في مدينة نصر أو مصر الجديدة الأسبوع ده؟',
            'أنا فصيلتي O- ومتاح في إسكندرية لو حد محتاج متبرع طارئ.',
            'تجربتي مع التبرع المنتظم: كل ٣ شهور بحس إني عملت حاجة مفيدة فعلاً.',
            'مين يعرف بنوك دم بتفتح يوم الجمعة في الجيزة؟',
            'ربنا يبارك في كل متبرع، أنقذتوا حياة أخويا بعد الحادثة.',
        ];
        $postIds = [];
        foreach ($texts as $i => $text) {
            $postIds[] = DB::table('posts')->insertGetId([
                'author_id' => $u[$i % count($u)], 'type' => 'normal',
                'text' => $text, 'status' => 'open',
                'created_at' => now()->subHours(2 * ($i + 1)),
            ]);
        }
        foreach ([[0, 1], [0, 2], [0, 7], [1, 0], [2, 4], [4, 3], [5, 10], [7, 1]] as [$post, $user]) {
            DB::table('post_reactions')->insert([
                'post_id' => $postIds[$post], 'user_id' => $u[$user], 'value' => 1,
                'created_at' => now()->subHour(), 'updated_at' => now()->subHour(),
            ]);
        }
        $cases = [
            ['مساهمة في عملية قسطرة قلب لطفل', 'طفل عمره 6 سنوات يحتاج لتدخل قسطرة قلب عاجل في معهد القلب القومي.', 'معهد القلب القومي — إمبابة', 'EG21', 45000, 28500, 34, 'instapay', 'حساب معهد القلب الخيري', 'wareed.heart@instapay', 'active', 4],
            ['توفير جلسات غسيل كلوي لـ 5 حالات', 'تغطية تكلفة 20 جلسة غسيل كلوي ومستلزمات طبية لمرضى غير قادرين.', 'مستشفى الدمرداش الجامعي', 'EG01', 20000, 12400, 19, 'vodafone_cash', 'محفظة دعم المرضى', '01000000000', 'active', 2],
            ['عملية زراعة كبد لشاب من المنصورة', 'شاب ٢٤ سنة محتاج زراعة كبد، والتكلفة شاملة العملية والمتابعة.', 'مستشفى المنصورة الجامعي', 'EG12', 180000, 64000, 87, 'bank', 'حساب دعم زراعة الأعضاء', '1000200030005000', 'active', 6],
            ['أجهزة تنفس صناعي لقسم الأطفال', 'شراء جهازين تنفس صناعي لقسم الأطفال بمستشفى عام في الإسكندرية.', 'مستشفى الجامعة الرئيسي بالإسكندرية', 'EG02', 95000, 41200, 53, 'instapay', 'حساب دعم المستشفى', 'wareed.alex@instapay', 'active', 3],
            ['كفالة جلسات كيماوي لمرضى الأورام', 'كفالة ١٠ جلسات علاج كيماوي لمرضى غير قادرين هذا الشهر.', 'المعهد القومي للأورام', 'EG01', 60000, 60000, 112, 'vodafone_cash', 'محفظة كفالة العلاج', '01000000001', 'completed', 12],
            ['تجهيز بنك دم مصغّر — حملة الشتاء', 'تم بحمد الله اكتمال المبلغ المطلوب لتوفير أكياس ومستلزمات سحب الدم.', 'مستشفى المنصورة الجامعي', 'EG12', 15000, 15000, 42, 'bank', 'البنك الأهلي المصري', '1000200030004000', 'completed', 10],
        ];
        $caseIds = [];
        foreach ($cases as [$title, $desc, $hospitalName, $gov, $goal, $collected, $donors, $type, $label, $number, $status, $daysAgo]) {
            $caseIds[] = DB::table('donation_cases')->insertGetId([
                'title' => $title, 'description' => $desc,
                'hospital_name' => $hospitalName, 'governorate_id' => $gov,
                'goal_amount' => $goal, 'collected_amount' => $collected,
                'donors_count' => $donors, 'transfer_type' => $type,
                'transfer_label' => $label, 'transfer_number' => $number,
                'status' => $status, 'show_in_ticker' => true,
                'completed_at' => $status === 'completed' ? now()->subDays(1) : null,
                'created_at' => now()->subDays($daysAgo),
                'updated_at' => now()->subHours(3),
            ]);
        }
        foreach ([
            [0, 'تم حجز موعد القسطرة وتجميع أكثر من 60% من التكلفة الحمد لله.', 10],
            [1, 'تم تسليم أول دفعة مستلزمات للمستشفى صباح اليوم.', 4],
            [2, 'اكتملت الفحوصات الأولية والمتبرع متوافق، باقي تجميع تكلفة العملية.', 20],
            [3, 'وصل عرض سعر الجهاز الأول وجاري التعاقد.', 8],
        ] as [$case, $text, $hoursAgo]) {
            DB::table('donation_updates')->insert([
                'case_id' => $caseIds[$case], 'text' => $text,
                'created_at' => now()->subHours($hoursAgo),
            ]);
        }
        DB::table('notifications')->insert([
            [
                'user_id' => $u[0], 'type' => 'new_request', 'post_id' => $r[0],
                'title' => 'عاجل: محتاجين متبرع O+ في القاهرة',
                'body' => '3 أكياس. وصلك لأن فصيلتك مطابقة وانت متاح للتبرع في محافظتك.',
                'params' => json_encode(['key' => 'new_request', 'bloodType' => 'O+', 'bagsNeeded' => 3, 'urgent' => true, 'governorateId' => 'EG01'], JSON_UNESCAPED_UNICODE),
                'created_at' => now()->subHours(2),
            ],
            [
                'user_id' => $u[1], 'type' => 'pledge', 'post_id' => $r[0],
                'title' => 'حد هيتبرع لطلبك',
                'body' => 'أحمد ياسر ضغط «هتبرع» على طلبك (O+).',
                'params' => json_encode(['key' => 'pledge', 'actorName' => 'أحمد ياسر', 'bloodType' => 'O+'], JSON_UNESCAPED_UNICODE),
                'created_at' => now()->subHour(),
            ],
        ]);
        DB::table('contact_messages')->insert([
            [
                'user_id' => $u[1], 'name' => 'سارة محمود', 'email' => 'sara@example.com',
                'phone' => '01123456789',
                'message' => 'هل يمكن إضافة مستشفى دار السلام التخصصي لدليل المستشفيات؟',
                'status' => 'open', 'is_read' => false, 'admin_reply' => null, 'replied_at' => null,
                'created_at' => now()->subHours(3),
            ],
        ]);
    }
}
