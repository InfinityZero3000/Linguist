<?php

namespace Tests\Feature\NoSql;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\LearningAssistanceResult;
use App\Models\LearningEvent;
use App\Models\Lesson;
use App\Models\Role;
use App\Models\User;
use App\Models\Vocabulary;
use App\Services\GraphSyncService;
use App\Services\LeaderboardService;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\LessonQuizSeeder;
use Database\Seeders\MongoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;
use Throwable;

/**
 * Kiểm thử End-to-End (E2E) thực tế trên cả 4 CSDL sống (không mock):
 * - MongoDB 8 (Replica Set rs0)
 * - Redis 8 (ZSET Leaderboard + HyperLogLog DAU + Health ping)
 * - Neo4j 5 (Bolt protocol: nosql:sync-graph + Cypher traversal /lessons/{id}/path)
 */
class PolyglotLiveE2ETest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $requireLive = (bool) env('NOSQL_LIVE_E2E', false);
        if (! $requireLive && ! $this->allAuxiliaryStoresReachable()) {
            $this->markTestSkipped('Đặt NOSQL_LIVE_E2E=1 (cùng Redis, Neo4j đang chạy) để chạy kiểm thử E2E 4 CSDL thật.');
        }
    }

    private function allAuxiliaryStoresReachable(): bool
    {
        try {
            Redis::connection()->command('ping');
            if (app(GraphSyncService::class)->lessonPath(0) === null) {
                return false;
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function test_live_e2e_mongodb_and_redis_learning_session_updates_leaderboard_and_dau(): void
    {
        $this->seed([CatalogSeeder::class, LessonQuizSeeder::class, MongoSeeder::class]);

        $learner = User::factory()->create([
            'name' => 'E2E Polyglot Learner',
            'role_id' => Role::where('slug', 'learner')->value('id'),
        ]);
        $leaderboard = app(LeaderboardService::class);
        Redis::del($leaderboard->weekKey(), $leaderboard->dauKey());

        $course = Course::where('slug', 'tieng-anh-giao-tiep')->firstOrFail();
        $lesson = Lesson::where('slug', 'nguyen-lieu-va-trai-cay')->firstOrFail();
        $word = Vocabulary::where('lesson_id', $lesson->id)->where('word', 'apple')->firstOrFail();
        $enrollment = Enrollment::create([
            'user_id' => $learner->id,
            'course_id' => $course->id,
            'status' => 'active',
            'enrolled_at' => now(),
        ]);

        $sessionRes = $this->actingAs($learner)
            ->withHeader('X-Request-ID', (string) Str::uuid())
            ->postJson('/api/v1/learning/sessions', [
                'enrollment_id' => $enrollment->id,
                'lesson_id' => $lesson->id,
            ])
            ->assertCreated();
        $sessionId = $sessionRes->json('data.id');

        $attemptRes = $this->actingAs($learner)
            ->withHeader('X-Request-ID', (string) Str::uuid())
            ->postJson("/api/v1/learning/sessions/{$sessionId}/attempts", [
                'activity_id' => "vocabulary:{$word->id}",
                'answer' => $word->meaning,
                'duration_ms' => 2400,
                'hint_count' => 0,
            ])
            ->assertOk()
            ->assertJsonPath('data.is_correct', true);

        $eventId = $attemptRes->json('data.event_id');
        $this->assertIsInt($eventId);
        $this->assertTrue(LearningEvent::whereKey($eventId)->where('is_correct', true)->exists());

        // Kiểm tra trực tiếp dữ liệu trên Redis thật qua API /api/v1/leaderboard
        $this->actingAs($learner)
            ->getJson('/api/v1/leaderboard?limit=5')
            ->assertOk()
            ->assertJsonPath('data.top.0.user_id', $learner->id)
            ->assertJsonPath('data.top.0.name', 'E2E Polyglot Learner')
            ->assertJsonPath('data.top.0.score', 1)
            ->assertJsonPath('data.daily_active_users', 1);
    }

    public function test_live_e2e_neo4j_sync_graph_and_recursive_lesson_path_traversal(): void
    {
        $this->seed([CatalogSeeder::class, LessonQuizSeeder::class, MongoSeeder::class]);

        $this->artisan('nosql:sync-graph')->assertSuccessful();

        $learner = User::factory()->create(['role_id' => Role::where('slug', 'learner')->value('id')]);
        $l1 = Lesson::where('slug', 'nguyen-lieu-va-trai-cay')->firstOrFail();
        $l2 = Lesson::where('slug', 'goi-mon-tai-nha-hang')->firstOrFail();
        $l3 = Lesson::where('slug', 'lich-trinh-va-cong-tac')->firstOrFail();

        // Bài 3 phụ thuộc đệ quy: Bài 3 -> Bài 2 (depth 1) -> Bài 1 (depth 2)
        $this->actingAs($learner)
            ->getJson("/api/v1/lessons/{$l3->id}/path")
            ->assertOk()
            ->assertJsonPath('meta.source', 'neo4j')
            ->assertJsonPath('data.lesson_id', $l3->id)
            ->assertJsonPath('data.prerequisites.0.id', $l1->id)
            ->assertJsonPath('data.prerequisites.0.depth', 2)
            ->assertJsonPath('data.prerequisites.1.id', $l2->id)
            ->assertJsonPath('data.prerequisites.1.depth', 1);

        // Bài 2 dạy từ thuộc chủ đề Food, nên related_vocabulary gợi ý các từ Food ở Bài 1 (apple, bread...)
        $l2Path = $this->actingAs($learner)
            ->getJson("/api/v1/lessons/{$l2->id}/path")
            ->assertOk()
            ->assertJsonPath('meta.source', 'neo4j');

        $relatedWords = collect($l2Path->json('data.related_vocabulary'))->pluck('word')->all();
        $this->assertContains('apple', $relatedWords);
        $this->assertContains('bread', $relatedWords);
    }

    public function test_live_e2e_health_check_and_mongo_lookup_aggregation(): void
    {
        $this->seed([CatalogSeeder::class, LessonQuizSeeder::class, MongoSeeder::class]);

        config(['cache.default' => 'redis']);
        $this->getJson('/health')
            ->assertOk()
            ->assertJsonPath('status', 'ok');

        // Kiểm chứng pipeline $lookup giữa learning_events và learning_assistance_results trên MongoDB thật
        $lookupRows = DB::connection('mongodb')->getCollection('learning_events')->aggregate([
            ['$match' => ['event_type' => 'ai_assistance']],
            ['$limit' => 5],
            ['$lookup' => [
                'from' => 'learning_assistance_results',
                'localField' => '_id',
                'foreignField' => 'learning_event_id',
                'as' => 'assistance',
            ]],
        ])->toArray();

        $this->assertNotEmpty($lookupRows);
        $this->assertGreaterThan(0, LearningAssistanceResult::count());
        $this->assertNotEmpty((array) ($lookupRows[0]['assistance'] ?? []));
    }
}
