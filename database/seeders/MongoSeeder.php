<?php

namespace Database\Seeders;

use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\LearningAssistanceResult;
use App\Models\LearningEvent;
use App\Models\Lesson;
use App\Models\Level;
use App\Models\MediaListeningSession;
use App\Models\OperationsAudit;
use App\Models\Topic;
use App\Models\Unit;
use App\Models\User;
use App\Models\Vocabulary;
use App\Models\VocabularyDeck;
use App\Services\LeaderboardService;
use App\Support\MongoIndexes;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MongoDB\BSON\UTCDateTime;

/**
 * Dữ liệu mẫu cho hệ thống đa mô hình NoSQL (MongoDB + Redis + Neo4j + Elasticsearch):
 * - Catalog đầy đủ cho Neo4j & Elasticsearch: Categories, Courses, Units, Lessons, Prerequisites (chuỗi 2 bậc),
 *   16 Vocabularies đa chủ đề (kèm tags, translation, pronunciation, definition), VocabularyDecks.
 * - ~5.000 learning_events trong 60 ngày + learning_assistance_results (cho $lookup N7),
 *   300 operations_audits, 200 audit_logs, 150 media_listening_sessions.
 * - Đồng bộ điểm xếp hạng tuần (ZSET) và người dùng hoạt động theo ngày (HyperLogLog) sang Redis.
 * Chạy lại được (idempotent):
 *   php artisan db:seed --class=MongoSeeder
 */
class MongoSeeder extends Seeder
{
    private const EVENT_TYPES = [
        'answer' => 65,
        'pronunciation' => 10,
        'vocabulary_review' => 10,
        'ai_assistance' => 5,
        'session_started' => 5,
        'session_completed' => 5,
    ];

    public function run(): void
    {
        mt_srand(20260803); // dữ liệu lặp lại được giữa các lần chạy
        MongoIndexes::ensure();

        $this->seedRichCatalogForGraphAndSearch();

        $users = User::query()->pluck('id')->all() ?: [1];
        $vocabIds = Vocabulary::query()->limit(500)->pluck('id')->all() ?: range(1, 200);
        $actors = array_slice($users, 0, 5);

        LearningAssistanceResult::where('metadata.seed', true)->delete();
        LearningEvent::where('metadata.seed', true)->delete();
        OperationsAudit::where('context.seed', true)->delete();
        AuditLog::where('seeded', true)->delete();
        MediaListeningSession::where('seeded', true)->delete();

        $now = now('UTC');
        $weights = [];
        foreach (self::EVENT_TYPES as $type => $weight) {
            array_push($weights, ...array_fill(0, $weight, $type));
        }

        $weeklyScores = [];
        for ($chunk = 0; $chunk < 10; $chunk++) {
            $rows = [];
            for ($i = 0; $i < 500; $i++) {
                $type = $weights[array_rand($weights)];
                $isAnswer = $type === 'answer';
                $isCorrect = $isAnswer ? random_int(1, 100) <= 68 : null;
                $userId = $users[array_rand($users)];
                if ($isAnswer && $isCorrect) {
                    $weeklyScores[$userId] = ($weeklyScores[$userId] ?? 0) + 1;
                }
                $rows[] = [
                    'user_id' => $userId,
                    // Không gắn phiên: id ngẫu nhiên sẽ dính vào phiên thật tạo sau (id tăng dần).
                    'learning_session_id' => null,
                    'event_type' => $type,
                    'request_id' => (string) Str::uuid(),
                    'is_correct' => $isCorrect,
                    'hint_level' => $isAnswer ? random_int(0, 3) : null,
                    'pronunciation_score' => $type === 'pronunciation' ? random_int(4000, 9900) / 100 : null,
                    'duration_ms' => random_int(800, 30000),
                    'occurred_at' => new UTCDateTime(Carbon::instance($now)->subMinutes(random_int(0, 60 * 24 * 60))->getTimestampMs()),
                    'metadata' => ['seed' => true, 'vocabulary_id' => $vocabIds[array_rand($vocabIds)], 'activity_id' => 'vocabulary:'.random_int(1, 200)],
                    'created_at' => new UTCDateTime($now->getTimestampMs()),
                    'updated_at' => new UTCDateTime($now->getTimestampMs()),
                ];
            }
            LearningEvent::insert($rows);
        }

        // Gắn kết quả AI hỗ trợ (learning_assistance_results) cho các sự kiện ai_assistance để demo $lookup (N7).
        $aiEventIds = LearningEvent::where('metadata.seed', true)
            ->where('event_type', 'ai_assistance')
            ->limit(60)
            ->pluck('id')
            ->all();
        foreach ($aiEventIds as $index => $eventId) {
            LearningAssistanceResult::create([
                'learning_event_id' => (int) $eventId,
                'request_id' => (string) Str::uuid(),
                'source' => $index % 4 === 0 ? 'fallback' : 'trace_cag',
                'status' => $index % 4 === 0 ? 'degraded' : 'ok',
                'schema_version' => 'v1',
                'diagnosis' => ['codes' => ['LEXICAL_CONFUSION'], 'summary' => 'Nhầm lẫn từ vựng gần nghĩa trong ngữ cảnh.'],
                'feedback' => 'Hãy chú ý ngữ cảnh câu và loại từ trước khi chọn đáp án.',
                'hints' => [
                    ['level' => 1, 'text' => 'Xem lại danh từ chỉ thực phẩm/đồ uống trong bài.'],
                    ['level' => 2, 'text' => 'Đối chiếu nghĩa tiếng Việt và ví dụ minh họa.'],
                ],
                'metadata' => ['seed' => true, 'latency_ms' => random_int(120, 850)],
            ]);
        }

        // Đồng bộ bảng xếp hạng tuần (ZSET) và người dùng hoạt động (HyperLogLog) sang Redis.
        $leaderboard = app(LeaderboardService::class);
        $leaderboard->resetWeek();
        foreach ($weeklyScores as $userId => $score) {
            $leaderboard->trackActive((int) $userId);
            $steps = min(25, max(1, intdiv((int) $score, 15)));
            for ($s = 0; $s < $steps; $s++) {
                $leaderboard->increment((int) $userId);
            }
        }

        $actions = ['catalog.lesson.updated', 'catalog.vocabulary.created', 'user.locked', 'user.role_changed', 'quota.versioned'];
        for ($i = 0; $i < 300; $i++) {
            $action = $actions[array_rand($actions)];
            OperationsAudit::create([
                'actor_id' => $actors[array_rand($actors)],
                'action' => $action,
                'target_type' => 'App\\Models\\'.Str::studly(explode('.', $action)[1] ?? 'Lesson'),
                'target_id' => (string) random_int(1, 100),
                'request_id' => (string) Str::uuid(),
                'context' => ['seed' => true, 'ip' => '10.0.0.'.random_int(1, 254)],
                'before_state' => ['status' => 'draft'],
                'after_state' => ['status' => 'published'],
                'occurred_at' => Carbon::instance($now)->subMinutes(random_int(0, 60 * 24 * 30)),
            ]);
        }

        for ($i = 0; $i < 200; $i++) {
            $log = new AuditLog(['actor_id' => $actors[array_rand($actors)], 'actor_email' => 'admin@example.com', 'actor_role' => 'ADMIN',
                'action' => ['USER_LOCKED', 'USER_UNLOCKED', 'ROLE_CHANGED', 'PASSWORD_RESET'][random_int(0, 3)],
                'resource' => 'User #'.random_int(1, 50), 'detail' => 'seeded', 'ip' => '10.0.0.'.random_int(1, 254), 'status' => 'SUCCESS']);
            $log->forceFill(['seeded' => true])->save();
        }

        for ($i = 0; $i < 150; $i++) {
            $duration = random_int(60, 900);
            $session = new MediaListeningSession(['user_id' => $users[array_rand($users)], 'source' => 'youtube', 'external_id' => 'seed'.$i,
                'title' => 'English listening #'.$i, 'channel' => ['BBC Learning English', 'TED-Ed', 'EnglishClass101'][random_int(0, 2)],
                'duration_seconds' => $duration, 'position_seconds' => random_int(0, $duration), 'watched_percentage' => random_int(0, 100),
                'shadowing_attempts' => random_int(0, 5), 'best_pronunciation_score' => random_int(4000, 9900) / 100]);
            $session->forceFill(['seeded' => true])->save();
        }

        $this->command?->info('MongoSeeder: catalog (units/lessons/prereqs/vocabularies/decks), 5000 learning_events, assistance_results, 300 operations_audits, 200 audit_logs, 150 media_listening_sessions, Redis leaderboard/DAU.');
    }

    /**
     * Bổ sung Units, Lessons có chuỗi tiên quyết 2 bậc và 16 từ vựng đa chủ đề cho khóa "tieng-anh-giao-tiep"
     * để Neo4j (`nosql:sync-graph`) và Elasticsearch (`nosql:index-search`) có đầy đủ node/cạnh/document khi demo.
     */
    private function seedRichCatalogForGraphAndSearch(): void
    {
        $topics = [];
        foreach ([
            'general' => 'General',
            'animals' => 'Animals',
            'food' => 'Food',
            'travel' => 'Travel',
            'business' => 'Business',
        ] as $slug => $name) {
            $topics[$slug] = Topic::updateOrCreate(['slug' => $slug], ['name' => $name]);
        }

        $level = Level::updateOrCreate(['slug' => 'intermediate'], ['name' => 'Intermediate', 'sort_order' => 2]);
        $category = CourseCategory::updateOrCreate(
            ['slug' => 'giao-tiep-thuc-te'],
            ['name' => 'Giao tiếp thực tế', 'description' => 'Ứng dụng tiếng Anh trong đời sống và công việc', 'sort_order' => 1, 'is_active' => true],
        );

        $course = Course::updateOrCreate(
            ['slug' => 'tieng-anh-giao-tiep'],
            [
                'level_id' => $level->id,
                'category_id' => $category->id,
                'title' => 'Tiếng Anh Giao Tiếp',
                'description' => 'Khóa học tập trung vào kỹ năng giao tiếp hằng ngày, ẩm thực, du lịch và môi trường làm việc.',
                'status' => 'published',
                'language' => 'en',
                'estimated_duration' => 120,
                'total_xp' => 450,
            ],
        );
        $course->topics()->sync([$topics['food']->id, $topics['travel']->id, $topics['business']->id]);

        $unit1 = Unit::updateOrCreate(
            ['course_id' => $course->id, 'sort_order' => 1],
            ['title' => 'Unit 1: Ẩm thực & Thực phẩm (Food & Dining)', 'description' => 'Từ vựng và mẫu câu gọi món, nguyên liệu và đồ uống.', 'status' => 'published'],
        );
        $unit2 = Unit::updateOrCreate(
            ['course_id' => $course->id, 'sort_order' => 2],
            ['title' => 'Unit 2: Du lịch & Công sở (Travel & Business)', 'description' => 'Giao tiếp tại sân bay, khách sạn và đàm phán công việc.', 'status' => 'published'],
        );

        $l1 = Lesson::updateOrCreate(
            ['course_id' => $course->id, 'slug' => 'nguyen-lieu-va-trai-cay'],
            ['unit_id' => $unit1->id, 'title' => 'Bài 1: Nguyên liệu và trái cây (Ingredients & Fruits)', 'content' => 'Từ vựng nền tảng về trái cây và thực phẩm hằng ngày.', 'sort_order' => 1, 'status' => 'published', 'estimated_minutes' => 15, 'xp_reward' => 30],
        );
        $l2 = Lesson::updateOrCreate(
            ['course_id' => $course->id, 'slug' => 'goi-mon-tai-nha-hang'],
            ['unit_id' => $unit1->id, 'title' => 'Bài 2: Gọi món tại nhà hàng (Ordering at a Restaurant)', 'content' => 'Cách đặt bàn, gọi đồ uống và thanh toán tại nhà hàng.', 'sort_order' => 2, 'status' => 'published', 'estimated_minutes' => 20, 'xp_reward' => 40],
        );
        $l3 = Lesson::updateOrCreate(
            ['course_id' => $course->id, 'slug' => 'lich-trinh-va-cong-tac'],
            ['unit_id' => $unit2->id, 'title' => 'Bài 3: Lịch trình du lịch và công tác (Travel & Business Trip)', 'content' => 'Lên kế hoạch chuyến đi, đặt phòng và họp đối tác.', 'sort_order' => 3, 'status' => 'published', 'estimated_minutes' => 25, 'xp_reward' => 50],
        );

        // Chuỗi tiên quyết 2 bậc trên Neo4j: Bài 3 -> Bài 2 -> Bài 1
        foreach ([[$l2->id, $l1->id], [$l3->id, $l2->id]] as [$lessonId, $prereqId]) {
            if (! DB::table('lesson_prerequisites')->where('lesson_id', $lessonId)->where('prerequisite_lesson_id', $prereqId)->exists()) {
                DB::table('lesson_prerequisites')->insert(['lesson_id' => $lessonId, 'prerequisite_lesson_id' => $prereqId]);
            }
        }

        $vocabItems = [
            ['ext' => 'demo-apple', 'word' => 'apple', 'meaning' => 'quả táo', 'def' => 'A round fruit with red, yellow, or green skin and firm white flesh', 'pron' => '/ˈæpəl/', 'pos' => 'noun', 'level' => 'beginner', 'tags' => ['fruit', 'food', 'basic'], 'topic' => 'food', 'lesson' => $l1->id, 'ex' => 'An apple a day keeps the doctor away.'],
            ['ext' => 'demo-apricot', 'word' => 'apricot', 'meaning' => 'quả mơ', 'def' => 'A small, soft, round fruit with yellow-orange flesh', 'pron' => '/ˈeɪprɪkɒt/', 'pos' => 'noun', 'level' => 'intermediate', 'tags' => ['fruit', 'food'], 'topic' => 'food', 'lesson' => $l1->id, 'ex' => 'Dried apricot is a healthy snack.'],
            ['ext' => 'demo-bread', 'word' => 'bread', 'meaning' => 'bánh mì', 'def' => 'Food made of flour, water, and yeast mixed together and baked', 'pron' => '/brɛd/', 'pos' => 'noun', 'level' => 'beginner', 'tags' => ['food', 'bakery', 'basic'], 'topic' => 'food', 'lesson' => $l1->id, 'ex' => 'She bakes fresh bread every morning.'],
            ['ext' => 'demo-orange', 'word' => 'orange', 'meaning' => 'quả cam', 'def' => 'A round sweet citrus fruit with a thick reddish-yellow rind', 'pron' => '/ˈɒrɪndʒ/', 'pos' => 'noun', 'level' => 'beginner', 'tags' => ['fruit', 'food', 'citrus'], 'topic' => 'food', 'lesson' => $l1->id, 'ex' => 'Would you like a glass of fresh orange juice?'],
            ['ext' => 'demo-rice', 'word' => 'rice', 'meaning' => 'cơm, gạo', 'def' => 'Small white or brown grains grown on wet land in warm countries as food', 'pron' => '/raɪs/', 'pos' => 'noun', 'level' => 'beginner', 'tags' => ['food', 'grain', 'basic'], 'topic' => 'food', 'lesson' => $l1->id, 'ex' => 'Steamed rice is a staple dish in Vietnam.'],
            ['ext' => 'demo-noodle', 'word' => 'noodle', 'meaning' => 'mì, bún, phở', 'def' => 'A strip, ring, or tube of pasta or a similar dough', 'pron' => '/ˈnuːdəl/', 'pos' => 'noun', 'level' => 'beginner', 'tags' => ['food', 'dish'], 'topic' => 'food', 'lesson' => $l2->id, 'ex' => 'We ordered two bowls of beef noodle soup.'],
            ['ext' => 'demo-espresso', 'word' => 'espresso', 'meaning' => 'cà phê espresso đậm đặc', 'def' => 'Strong black coffee made by forcing steam through ground coffee beans', 'pron' => '/eˈspresəʊ/', 'pos' => 'noun', 'level' => 'intermediate', 'tags' => ['drink', 'food', 'cafe'], 'topic' => 'food', 'lesson' => $l2->id, 'ex' => 'He starts his workday with a double espresso.'],
            ['ext' => 'demo-appetizer', 'word' => 'appetizer', 'meaning' => 'món khai vị', 'def' => 'A small dish of food or a drink taken before a meal to stimulate the appetite', 'pron' => '/ˈæpɪtaɪzər/', 'pos' => 'noun', 'level' => 'intermediate', 'tags' => ['food', 'restaurant'], 'topic' => 'food', 'lesson' => $l2->id, 'ex' => 'We shared spring rolls as an appetizer.'],
            ['ext' => 'demo-reservation', 'word' => 'reservation', 'meaning' => 'sự đặt chỗ trước', 'def' => 'An arrangement to have a table, room, or seat kept for you', 'pron' => '/ˌrezəˈveɪʃn/', 'pos' => 'noun', 'level' => 'intermediate', 'tags' => ['restaurant', 'travel', 'service'], 'topic' => 'travel', 'lesson' => $l2->id, 'ex' => 'I would like to make a dinner reservation for two.'],
            ['ext' => 'demo-itinerary', 'word' => 'itinerary', 'meaning' => 'lịch trình chuyến đi', 'def' => 'A planned route or journey and schedule of activities', 'pron' => '/aɪˈtɪnərəri/', 'pos' => 'noun', 'level' => 'advanced', 'tags' => ['travel', 'planning'], 'topic' => 'travel', 'lesson' => $l3->id, 'ex' => 'Our tour guide sent the updated itinerary.'],
            ['ext' => 'demo-boarding', 'word' => 'boarding pass', 'meaning' => 'thẻ lên máy bay', 'def' => 'A document provided by an airline during check-in giving permission to board', 'pron' => '/ˈbɔːdɪŋ pɑːs/', 'pos' => 'noun', 'level' => 'intermediate', 'tags' => ['travel', 'airport'], 'topic' => 'travel', 'lesson' => $l3->id, 'ex' => 'Please show your passport and boarding pass at the gate.'],
            ['ext' => 'demo-application', 'word' => 'application', 'meaning' => 'đơn đăng ký, ứng dụng', 'def' => 'A formal request or a software program designed for end users', 'pron' => '/ˌæplɪˈkeɪʃn/', 'pos' => 'noun', 'level' => 'intermediate', 'tags' => ['business', 'technology'], 'topic' => 'business', 'lesson' => $l3->id, 'ex' => 'Submit your visa application at least two weeks in advance.'],
            ['ext' => 'demo-negotiation', 'word' => 'negotiation', 'meaning' => ' sự đàm phán, thương lượng', 'def' => 'Discussion aimed at reaching an agreement', 'pron' => '/nɪˌɡəʊʃiˈeɪʃn/', 'pos' => 'noun', 'level' => 'advanced', 'tags' => ['business', 'meeting'], 'topic' => 'business', 'lesson' => $l3->id, 'ex' => 'Contract negotiation requires patience and preparation.'],
            ['ext' => 'demo-elephant', 'word' => 'elephant', 'meaning' => 'con voi', 'def' => 'A very large plant-eating mammal with a prehensile trunk and long curved ivory tusks', 'pron' => '/ˈɛlɪfənt/', 'pos' => 'noun', 'level' => 'beginner', 'tags' => ['animals', 'wildlife', 'basic'], 'topic' => 'animals', 'lesson' => null, 'ex' => 'The African elephant is the largest land animal.'],
            ['ext' => 'demo-cheetah', 'word' => 'cheetah', 'meaning' => 'báo săn cheetah', 'def' => 'A large slender spotted cat found in Africa and parts of Asia, the fastest animal on land', 'pron' => '/ˈtʃiːtə/', 'pos' => 'noun', 'level' => 'intermediate', 'tags' => ['animals', 'wildlife'], 'topic' => 'animals', 'lesson' => null, 'ex' => 'A cheetah can accelerate from 0 to 100 km/h in seconds.'],
            ['ext' => 'demo-butterfly', 'word' => 'butterfly', 'meaning' => 'con bướm', 'def' => 'A nectar-feeding insect with two pairs of large, typically brightly colored wings', 'pron' => '/ˈbʌtəflaɪ/', 'pos' => 'noun', 'level' => 'beginner', 'tags' => ['animals', 'nature'], 'topic' => 'animals', 'lesson' => null, 'ex' => 'A colorful butterfly landed on the flower.'],
        ];

        $deckSync = [];
        foreach ($vocabItems as $idx => $item) {
            $vocab = Vocabulary::updateOrCreate(
                ['source_system' => 'local', 'external_id' => $item['ext']],
                [
                    'lesson_id' => $item['lesson'],
                    'topic_id' => $topics[$item['topic']]->id,
                    'word' => $item['word'],
                    'meaning' => trim($item['meaning']),
                    'definition' => $item['def'],
                    'pronunciation' => $item['pron'],
                    'part_of_speech' => $item['pos'],
                    'difficulty_level' => $item['level'],
                    'tags' => $item['tags'],
                    'example' => $item['ex'],
                    'translation' => ['vi' => trim($item['meaning'])],
                ],
            );
            $deckSync[$vocab->id] = ['sort_order' => $idx + 1];
        }

        $deck = VocabularyDeck::updateOrCreate(
            ['slug' => 'essential-english-demo'],
            ['name' => 'Bộ từ vựng Tiếng Anh Thiết yếu (NoSQL Demo)', 'description' => '16 từ vựng mẫu đa chủ đề dùng cho tìm kiếm Elasticsearch và đồ thị Neo4j.', 'is_public' => true],
        );
        $deck->vocabularies()->sync($deckSync);
    }
}
