<?php

namespace Tests\Feature\NoSql;

use App\Models\LearningEvent;
use App\Models\Role;
use App\Models\TeacherAssignment;
use App\Models\User;
use App\Observers\LearningEventObserver;
use App\Services\CassandraService;
use App\Services\LeaderboardService;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class CassandraServiceTest extends TestCase
{
    public function test_builds_valid_cql_v4_query_frame(): void
    {
        $cql = 'SELECT release_version FROM system.local';
        $body = CassandraService::buildQueryBody($cql);
        $frame = CassandraService::buildFrame(0x07, $body, 3);

        $header = unpack('Cversion/Cflags/nstream/Copcode/Nlength', substr($frame, 0, 9));

        $this->assertSame(0x04, $header['version']);
        $this->assertSame(0x00, $header['flags']);
        $this->assertSame(3, $header['stream']);
        $this->assertSame(0x07, $header['opcode']);
        $this->assertSame(strlen($body), $header['length']);
        $this->assertStringContainsString($cql, $frame);
    }

    public function test_parses_cql_v4_rows_result_including_typed_columns_and_null_values(): void
    {
        $packShortStr = static fn (string $s): string => pack('n', strlen($s)).$s;

        // RESULT kind = ROWS (0x0002), flags = Global_tables_spec (0x0001), col_count = 5
        $body = pack('NNN', 0x0002, 0x0001, 5);
        $body .= $packShortStr('english_learning');
        $body .= $packShortStr('learning_events_by_user');
        $body .= $packShortStr('id').pack('n', 0x0002); // bigint
        $body .= $packShortStr('event_type').pack('n', 0x000D); // varchar
        $body .= $packShortStr('is_correct').pack('n', 0x0004); // boolean
        $body .= $packShortStr('duration_ms').pack('n', 0x0009); // int
        $body .= $packShortStr('occurred_at').pack('n', 0x000B); // timestamp

        $tsMs = 1797120000000;
        $body .= pack('N', 2); // 2 rows
        // Row 1
        $body .= pack('NJ', 8, 42)
            .pack('N', 6).'answer'
            .pack('NC', 1, 1)
            .pack('NN', 4, 850)
            .pack('NJ', 8, $tsMs);
        // Row 2 with NULLs
        $body .= pack('NJ', 8, 43)
            .pack('N', 10).'hint_shown'
            .pack('N', 0xFFFFFFFF)
            .pack('N', 0xFFFFFFFF)
            .pack('NJ', 8, $tsMs);

        $rows = CassandraService::parseResultRows($body);

        $this->assertCount(2, $rows);
        $this->assertSame(42, $rows[0]['id']);
        $this->assertSame('answer', $rows[0]['event_type']);
        $this->assertTrue($rows[0]['is_correct']);
        $this->assertSame(850, $rows[0]['duration_ms']);
        $this->assertStringStartsWith('2026-', $rows[0]['occurred_at']);
        $this->assertSame(43, $rows[1]['id']);
        $this->assertNull($rows[1]['is_correct']);
        $this->assertNull($rows[1]['duration_ms']);
    }

    public function test_learning_event_observer_pushes_new_events_to_cassandra_when_enabled(): void
    {
        config([
            'services.nosql.role_stores' => true,
            'services.cassandra.host' => 'cassandra',
        ]);

        $leaderboard = Mockery::mock(LeaderboardService::class);
        $leaderboard->shouldReceive('increment')->once()->with(7);
        $leaderboard->shouldReceive('trackActive')->once()->with(7);

        $cassandra = Mockery::mock(CassandraService::class);
        $cassandra->shouldReceive('isConfigured')->once()->andReturn(true);
        $cassandra->shouldReceive('recordEvent')->once();

        $event = new LearningEvent([
            'user_id' => 7,
            'event_type' => 'answer',
            'is_correct' => true,
        ]);

        (new LearningEventObserver($leaderboard, $cassandra))->created($event);
        $this->addToAssertionCount(1);
    }

    public function test_teacher_activity_timeline_reads_from_cassandra_and_falls_back_to_mongodb(): void
    {
        $teacherRole = Role::firstOrCreate(['slug' => 'teacher'], ['name' => 'Teacher']);
        $learnerRole = Role::firstOrCreate(['slug' => 'learner'], ['name' => 'Learner']);

        $teacher = User::factory()->create(['role_id' => $teacherRole->id]);
        $learner = User::factory()->create(['role_id' => $learnerRole->id]);
        TeacherAssignment::create(['teacher_id' => $teacher->id, 'learner_id' => $learner->id]);

        LearningEvent::query()->where('request_id', 'req-cass-test-1')->delete();
        $event = LearningEvent::create([
            'user_id' => $learner->id,
            'event_type' => 'answer',
            'request_id' => 'req-cass-test-1',
            'is_correct' => true,
            'duration_ms' => 420,
            'occurred_at' => now('UTC'),
        ]);

        config([
            'services.nosql.role_stores' => true,
            'services.cassandra.host' => 'cassandra',
        ]);

        $this->mock(CassandraService::class, function (MockInterface $mock) use ($learner): void {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('recentEventsForUser')
                ->once()
                ->with($learner->id, now('UTC')->format('Y-m'), 50)
                ->andReturn([
                    [
                        'id' => 1,
                        'user_id' => $learner->id,
                        'event_month' => now('UTC')->format('Y-m'),
                        'occurred_at' => now('UTC')->toISOString(),
                        'event_type' => 'answer',
                        'is_correct' => true,
                        'hint_level' => null,
                        'pronunciation_score' => null,
                        'duration_ms' => 420,
                    ],
                ]);
        });

        $this->actingAs($teacher)
            ->getJson("/api/v1/teacher/learners/{$learner->id}/activity-timeline")
            ->assertOk()
            ->assertJsonPath('meta.source', 'cassandra')
            ->assertJsonPath('meta.count', 1);

        // Fallback về MongoDB khi Cassandra lỗi
        $this->mock(CassandraService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('recentEventsForUser')->once()->andThrow(new \RuntimeException('cassandra down'));
        });

        $this->actingAs($teacher)
            ->getJson("/api/v1/teacher/learners/{$learner->id}/activity-timeline")
            ->assertOk()
            ->assertJsonPath('meta.source', 'mongodb')
            ->assertJsonPath('meta.count', 1);

        $event->delete();
        TeacherAssignment::query()->where('teacher_id', $teacher->id)->where('learner_id', $learner->id)->delete();
        $teacher->delete();
        $learner->delete();
    }
}
