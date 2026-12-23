<?php

namespace Database\Seeders;

use App\Services\LocationsService;
use App\Services\SecurityService;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $security = app(SecurityService::class);
        $locations = app(LocationsService::class);
        $locations->ensureSeeded();

        // 1. Seed real Egyptian hospitals from database/data/hospitals/egypt-major.json
        $hospitalsPath = base_path('database/data/hospitals/egypt-major.json');
        if (is_file($hospitalsPath)) {
            $list = json_decode((string) file_get_contents($hospitalsPath), true) ?: [];
            foreach ($list as $h) {
                DB::table('hospitals')->insertOrIgnore([
                    'name_ar' => $h['nameAr'],
                    'name_en' => $h['nameEn'] ?? null,
                    'governorate_id' => $h['governorateId'],
                    'district_id' => $h['districtId'] ?? null,
                    'latitude' => (float) $h['latitude'],
                    'longitude' => (float) $h['longitude'],
                    'source' => $h['source'] ?? 'seed',
                    'source_ref' => $h['sourceRef'] ?? null,
                    'verified_at' => !empty($h['verifiedAt']) ? Carbon::parse($h['verifiedAt']) : now(),
                    'is_active' => true,
                    'created_at' => now(),
                ]);
            }
        }

        // Demo users/requests below are local-only: never create known-
        // password accounts outside local/testing. Hospitals and locations
        // above are the production-safe part of this seeder.
        if (!app()->environment(['local', 'testing'])) {
            return;
        }

        // 2. Seed realistic Egyptian demo users (local/testing only)
        $pw = $security->hashPassword('12345678');
        $demoUsers = [
            ['name' => 'أحمد ياسر', 'phone' => '01012345678', 'blood_type' => 'O+', 'governorate_id' => 'EG01', 'district_id' => 'EG0126', 'donations_count' => 4],
            ['name' => 'سارة محمود', 'phone' => '01123456789', 'blood_type' => 'A+', 'governorate_id' => 'EG01', 'district_id' => 'EG0104', 'donations_count' => 2],
            ['name' => 'محمد حسن', 'phone' => '01234567890', 'blood_type' => 'B+', 'governorate_id' => 'EG21', 'district_id' => 'EG2103', 'donations_count' => 5],
            ['name' => 'نور الدين علي', 'phone' => '01545678901', 'blood_type' => 'O-', 'governorate_id' => 'EG02', 'district_id' => 'EG0203', 'donations_count' => 7],
            ['name' => 'مريم طارق', 'phone' => '01098765432', 'blood_type' => 'AB+', 'governorate_id' => 'EG12', 'district_id' => 'EG1201', 'donations_count' => 1],
            ['name' => 'كريم عبد الله', 'phone' => '01187654321', 'blood_type' => 'A-', 'governorate_id' => 'EG01', 'district_id' => 'EG0128', 'donations_count' => 3],
        ];

        $userIds = [];
        foreach ($demoUsers as $idx => $u) {
            $userIds[] = DB::table('users')->insertGetId([
                'name' => $u['name'],
                'phone' => $u['phone'],
                'password_hash' => $pw,
                'token_version' => 0,
                'blood_type' => $u['blood_type'],
                'governorate_id' => $u['governorate_id'],
                'district_id' => $u['district_id'],
                'is_available' => true,
                'notifications_enabled' => true,
                'donations_count' => $u['donations_count'],
                'last_donation_at' => now()->subDays(30 * ($idx + 1)),
                'created_at' => now()->subDays(20 - $idx),
            ]);
        }

        $hCairo1 = DB::table('hospitals')->where('governorate_id', 'EG01')->first();
        $hCairo2 = DB::table('hospitals')->where('governorate_id', 'EG01')->skip(1)->first();
        $hGiza = DB::table('hospitals')->where('governorate_id', 'EG21')->first();
        $hAlex = DB::table('hospitals')->where('governorate_id', 'EG02')->first();
        $hDakahlia = DB::table('hospitals')->where('governorate_id', 'EG12')->first();

        // 3. Seed blood requests
        $requestsData = [
            [
                'author_id' => $userIds[1],
                'blood_type' => 'O+',
                'bags_needed' => 3,
                'bags_collected' => 1,
                'hospital_id' => $hCairo1?->id,
                'hospital_name' => $hCairo1?->name_ar ?? 'مستشفى قصر العيني الجامعي',
                'governorate_id' => 'EG01',
                'district_id' => 'EG0103',
                'urgency' => 'critical',
                'deadline' => now()->addHours(10),
                'contact_phone' => '01123456789',
                'notes' => 'حالة طارئة في قسم الجراحة، برجاء التواصل قبل التوجه للمستشفى.',
                'status' => 'open',
                'is_verified' => true,
                'created_at' => now()->subHours(2),
            ],
            [
                'author_id' => $userIds[2],
                'blood_type' => 'A+',
                'bags_needed' => 2,
                'bags_collected' => 0,
                'hospital_id' => $hCairo2?->id,
                'hospital_name' => $hCairo2?->name_ar ?? 'مستشفى الدمرداش الجامعي',
                'governorate_id' => 'EG01',
                'district_id' => 'EG0122',
                'urgency' => 'within_24h',
                'deadline' => now()->addHours(20),
                'contact_phone' => '01234567890',
                'notes' => 'عملية قلب مفتوح غداً صباحاً.',
                'status' => 'open',
                'is_verified' => true,
                'created_at' => now()->subHours(5),
            ],
            [
                'author_id' => $userIds[3],
                'blood_type' => 'O-',
                'bags_needed' => 4,
                'bags_collected' => 1,
                'hospital_id' => $hAlex?->id,
                'hospital_name' => $hAlex?->name_ar ?? 'مستشفى الجامعة الرئيسي بالإسكندرية',
                'governorate_id' => 'EG02',
                'district_id' => 'EG0203',
                'urgency' => 'critical',
                'deadline' => now()->addHours(8),
                'contact_phone' => '01545678901',
                'notes' => 'فصيلة نادرة مطلوبة بشكل عاجل في العناية المركزة.',
                'status' => 'open',
                'is_verified' => true,
                'created_at' => now()->subHours(1),
            ],
            [
                'author_id' => $userIds[4],
                'blood_type' => 'B+',
                'bags_needed' => 2,
                'bags_collected' => 0,
                'hospital_id' => $hDakahlia?->id,
                'hospital_name' => $hDakahlia?->name_ar ?? 'مستشفى المنصورة الجامعي',
                'governorate_id' => 'EG12',
                'district_id' => 'EG1201',
                'urgency' => 'scheduled',
                'deadline' => now()->addDays(3),
                'contact_phone' => '01098765432',
                'notes' => 'موعد العملية يوم الخميس القادم.',
                'status' => 'open',
                'is_verified' => false,
                'created_at' => now()->subHours(9),
            ],
            [
                'author_id' => $userIds[0],
                'blood_type' => 'A-',
                'bags_needed' => 2,
                'bags_collected' => 2,
                'hospital_id' => $hGiza?->id,
                'hospital_name' => $hGiza?->name_ar ?? 'مستشفى إمبابة العام',
                'governorate_id' => 'EG21',
                'district_id' => 'EG2103',
                'urgency' => 'within_24h',
                'deadline' => now()->subHours(6),
                'contact_phone' => '01012345678',
                'notes' => 'تم تغطية العدد بالكامل الحمد لله، شكراً لكل المتبرعين.',
                'status' => 'fulfilled',
                'is_verified' => true,
                'created_at' => now()->subDays(2),
            ],
        ];

        $requestIds = [];
        foreach ($requestsData as $r) {
            $requestIds[] = DB::table('posts')->insertGetId(array_merge($r, [
                'type' => 'blood_request',
                'district_ids' => $r['district_id'] ? json_encode([$r['district_id']]) : null,
            ]));
        }

        // 4. Seed pledges (on_the_way & donated so recent ticker works immediately)
        DB::table('pledges')->insert([
            [
                'post_id' => $requestIds[0],
                'donor_id' => $userIds[0],
                'status' => 'on_the_way',
                'show_in_ticker' => true,
                'created_at' => now()->subMinutes(45),
                'updated_at' => now()->subMinutes(45),
            ],
            [
                'post_id' => $requestIds[0],
                'donor_id' => $userIds[5],
                'status' => 'donated',
                'show_in_ticker' => true,
                'created_at' => now()->subHours(1),
                'updated_at' => now()->subMinutes(20),
            ],
            [
                'post_id' => $requestIds[4],
                'donor_id' => $userIds[2],
                'status' => 'donated',
                'show_in_ticker' => true,
                'created_at' => now()->subDay(),
                'updated_at' => now()->subHours(12),
            ],
        ]);

        // 5. Seed community posts & reactions
        $communityTexts = [
            'الحمد لله تبرعت اليوم في قصر العيني والموضوع أخد أقل من ربع ساعة، ربنا يشفي كل مريض ❤️',
            'تذكير مهم: اشرب مياه كويس وكل وجبة خفيفة قبل التبرع بالدم بساعتين.',
            'شكراً لكل شخص استجاب لطلب والدي الأسبوع اللي فات، ربنا يجعله في ميزان حسناتكم.',
            'هل في حملة تبرع بالدم قريبة في مدينة نصر أو مصر الجديدة الأسبوع ده؟',
        ];
        $postIds = [];
        foreach ($communityTexts as $i => $text) {
            $postIds[] = DB::table('posts')->insertGetId([
                'author_id' => $userIds[$i % count($userIds)],
                'type' => 'normal',
                'text' => $text,
                'status' => 'open',
                'created_at' => now()->subHours(3 * ($i + 1)),
            ]);
        }

        DB::table('post_reactions')->insert([
            ['post_id' => $postIds[0], 'user_id' => $userIds[1], 'value' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['post_id' => $postIds[0], 'user_id' => $userIds[2], 'value' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['post_id' => $postIds[1], 'user_id' => $userIds[0], 'value' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);

        // 6. Seed donation cases & updates
        $case1 = DB::table('donation_cases')->insertGetId([
            'title' => 'مساهمة في عملية قسطرة قلب لطفل',
            'description' => 'طفل عمره 6 سنوات يحتاج لتدخل قسطرة قلب عاجل في معهد القلب القومي.',
            'hospital_name' => 'معهد القلب القومي — إمبابة',
            'governorate_id' => 'EG21',
            'goal_amount' => 45000,
            'collected_amount' => 28500,
            'donors_count' => 34,
            'transfer_type' => 'instapay',
            'transfer_label' => 'حساب معهد القلب الخيري',
            'transfer_number' => 'wareed.heart@instapay',
            'status' => 'active',
            'show_in_ticker' => true,
            'created_at' => now()->subDays(4),
            'updated_at' => now()->subHours(6),
        ]);

        $case2 = DB::table('donation_cases')->insertGetId([
            'title' => 'توفير جلسات غسيل كلوي لـ 5 حالات',
            'description' => 'تغطية تكلفة 20 جلسة غسيل كلوي ومستلزمات طبية لمرضى غير قادرين.',
            'hospital_name' => 'مستشفى الدمرداش الجامعي',
            'governorate_id' => 'EG01',
            'goal_amount' => 20000,
            'collected_amount' => 12400,
            'donors_count' => 19,
            'transfer_type' => 'vodafone_cash',
            'transfer_label' => 'محفظة دعم المرضى',
            'transfer_number' => '01000000000',
            'status' => 'active',
            'show_in_ticker' => true,
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subHours(3),
        ]);

        DB::table('donation_cases')->insert([
            'title' => 'تجهيز بنك دم مصغّر — حملة الشتاء',
            'description' => 'تم بحمد الله اكتمال المبلغ المطلوب لتوفير أكياس ومستلزمات سحب الدم.',
            'hospital_name' => 'مستشفى المنصورة الجامعي',
            'governorate_id' => 'EG12',
            'goal_amount' => 15000,
            'collected_amount' => 15000,
            'donors_count' => 42,
            'transfer_type' => 'bank',
            'transfer_label' => 'البنك الأهلي المصري',
            'transfer_number' => '1000200030004000',
            'status' => 'completed',
            'show_in_ticker' => true,
            'completed_at' => now()->subDay(),
            'created_at' => now()->subDays(10),
            'updated_at' => now()->subDay(),
        ]);

        DB::table('donation_updates')->insert([
            ['case_id' => $case1, 'text' => 'تم حجز موعد القسطرة وتجميع أكثر من 60% من التكلفة الحمد لله.', 'created_at' => now()->subHours(10)],
            ['case_id' => $case2, 'text' => 'تم تسليم أول دفعة مستلزمات للمستشفى صباح اليوم.', 'created_at' => now()->subHours(4)],
        ]);

        // 7. Seed notifications & contact messages
        DB::table('notifications')->insert([
            [
                'user_id' => $userIds[0],
                'type' => 'new_request',
                'post_id' => $requestIds[0],
                'title' => 'عاجل: محتاجين متبرع O+ في القاهرة',
                'body' => '3 أكياس · مستشفى قصر العيني الجامعي. وصلك لأن فصيلتك مطابقة وانت متاح للتبرع في محافظتك.',
                'params' => json_encode([
                    'key' => 'new_request',
                    'bloodType' => 'O+',
                    'bagsNeeded' => 3,
                    'hospitalName' => 'مستشفى قصر العيني الجامعي',
                    'urgent' => true,
                    'governorateId' => 'EG01',
                    'districtId' => 'EG0103',
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => now()->subHours(2),
            ],
            [
                'user_id' => $userIds[0],
                'type' => 'new_donation',
                'post_id' => null,
                'title' => 'حالة تبرع جديدة: مساهمة في عملية قسطرة قلب لطفل',
                'body' => 'معهد القلب القومي — إمبابة. افتح تبويب «تبرعات» لمعرفة التفاصيل.',
                'params' => json_encode([
                    'key' => 'new_donation',
                    'donationTitle' => 'مساهمة في عملية قسطرة قلب لطفل',
                    'hospitalName' => 'معهد القلب القومي — إمبابة',
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => now()->subHour(),
            ],
        ]);

        DB::table('contact_messages')->insert([
            [
                'user_id' => $userIds[1],
                'name' => 'سارة محمود',
                'email' => 'sara@example.com',
                'phone' => '01123456789',
                'message' => 'هل يمكن إضافة مستشفى دار السلام التخصصي لدليل المستشفيات؟',
                'status' => 'open',
                'is_read' => false,
                'admin_reply' => null,
                'replied_at' => null,
                'created_at' => now()->subHours(3),
            ],
            [
                'user_id' => $userIds[2],
                'name' => 'محمد حسن',
                'email' => 'mohamed@example.com',
                'phone' => '01234567890',
                'message' => 'التطبيق ممتاز جداً، جزاكم الله خيراً على المجهود.',
                'status' => 'replied',
                'is_read' => true,
                'admin_reply' => 'شكراً لك يا محمد، سعداء جداً برأيك!',
                'replied_at' => now()->subHour(),
                'created_at' => now()->subDay(),
            ],
        ]);
    }
}
