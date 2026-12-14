<?php

namespace Tests\Feature\NoSql;

use App\Models\LearningEvent;
use App\Models\User;
use App\Observers\LearningEventObserver;
use App\Services\CassandraService;
use App\Services\LeaderboardService;
use Illuminate\Support\Facades\Redis;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class LeaderboardTest extends TestCase
{
    public function test_increment_uses_weekly_zset_with_ttl(): void
    {
        $service = new LeaderboardService;
        Redis::shouldReceive('zincrby')->once()->with($service->weekKey(), 1, '7');
        Redis::shouldReceive('expire')->once()->with($service->weekKey(), 14 * 86400);

        $service->increment(7);
        $this->assertMatchesRegularExpression('/^leaderboard:\d{4}-W\d{2}$/', $service->weekKey());
    }

    public function test_track_active_uses_hyperloglog(): void
    {
        $service = new LeaderboardService;
        Redis::shouldReceive('pfadd')->once()->with($service->dauKey(), ['7']);
        Redis::shouldReceive('expire')->once();
        Redis::shouldReceive('pfcount')->once()->with($service->dauKey())->andReturn(3);

        $service->trackActive(7);
        $this->assertSame(3, $service->dailyActiveUsers());
    }

    public function test_top_resolves_names_in_one_query(): void
    {
        $a = User::factory()->create(['name' => 'Alice']);
        $b = User::factory()->create(['name' => 'Bob']);
        Redis::shouldReceive('zrevrange')->once()->andReturn([(string) $b->id => '9', (string) $a->id => '4']);

        // The Mongo connection does not fire QueryExecuted; its command-monitoring query log is the equivalent.
        $mongo = \DB::connection('mongodb');
        $mongo->enableQueryLog();
        $top = (new LeaderboardService)->top(10);
        $queries = count($mongo->getQueryLog());
        $mongo->disableQueryLog();

        $this->assertSame(1, $queries);
        $this->assertSame([
            ['rank' => 1, 'user_id' => $b->id, 'name' => 'Bob', 'score' => 9],
            ['rank' => 2, 'user_id' => $a->id, 'name' => 'Alice', 'score' => 4],
        ], $top);
    }

    public function test_forget_removes_user_from_current_and_previous_week(): void
    {
        $service = new LeaderboardService;
        Redis::shouldReceive('zrem')->once()->with($service->weekKey(), '7');
        Redis::shouldReceive('zrem')->once()->with($service->weekKey(now()->subWeek()), '7');

        $service->forget(7);
    }

    public function test_redis_outage_never_throws(): void
    {
        Redis::shouldReceive('zrem')->andThrow(new RuntimeException('down'));
        (new LeaderboardService)->forget(1);

        Redis::shouldReceive('zincrby')->andThrow(new RuntimeException('down'));
        Redis::shouldReceive('pfadd')->andThrow(new RuntimeException('down'));
        Redis::shouldReceive('pfcount')->andThrow(new RuntimeException('down'));
        Redis::shouldReceive('zrevrange')->andThrow(new RuntimeException('down'));
        $service = new LeaderboardService;

        $service->increment(1);
        $service->trackActive(1);
        $this->assertSame(0, $service->dailyActiveUsers());
        $this->assertSame([], $service->top());
    }

    public function test_observer_scores_only_correct_answers_and_always_tracks_dau(): void
    {
        $observer = new LearningEventObserver(
            $this->mock(LeaderboardService::class, function (MockInterface $m): void {
                $m->shouldReceive('increment')->once()->with(5);
                $m->shouldReceive('trackActive')->times(3)->with(5);
            }),
            app(CassandraService::class),
        );

        $observer->created(new LearningEvent(['user_id' => 5, 'event_type' => 'answer', 'is_correct' => true]));
        $observer->created(new LearningEvent(['user_id' => 5, 'event_type' => 'answer', 'is_correct' => false]));
        $observer->created(new LearningEvent(['user_id' => 5, 'event_type' => 'hint', 'is_correct' => true]));
    }

    public function test_rolled_back_event_never_reaches_redis_but_committed_one_does(): void
    {
        $this->mock(LeaderboardService::class, function (MockInterface $m): void {
            // Only the committed event may score: the rolled-back one must leave Redis untouched.
            $m->shouldReceive('increment')->once()->with(5);
            $m->shouldReceive('trackActive')->once()->with(5);
        });
        $event = ['user_id' => 5, 'event_type' => 'answer', 'is_correct' => true];
        $mongo = \DB::connection('mongodb');

        try {
            $mongo->transaction(function () use ($event): void {
                LearningEvent::create($event);
                throw new RuntimeException('force rollback');
            });
        } catch (RuntimeException) {
            // expected
        }
        $mongo->transaction(fn () => LearningEvent::create($event));
    }

    public function test_observer_is_registered_on_learning_event(): void
    {
        $this->assertTrue(LearningEvent::getEventDispatcher()->hasListeners('eloquent.created: '.LearningEvent::class));
    }

    public function test_endpoint_requires_auth_and_returns_envelope(): void
    {
        $this->getJson('/api/v1/leaderboard')->assertUnauthorized();

        $this->mock(LeaderboardService::class, function (MockInterface $m): void {
            $m->shouldReceive('top')->once()->with(5)->andReturn([['rank' => 1, 'user_id' => 1, 'name' => 'A', 'score' => 2]]);
            $m->shouldReceive('dailyActiveUsers')->once()->andReturn(4);
        });
        $this->actingAs(User::factory()->create())->getJson('/api/v1/leaderboard?limit=5')
            ->assertOk()
            ->assertJsonPath('data.top.0.name', 'A')
            ->assertJsonPath('data.daily_active_users', 4)
            ->assertJsonStructure(['data' => ['week', 'top', 'daily_active_users'], 'meta']);
    }
}
