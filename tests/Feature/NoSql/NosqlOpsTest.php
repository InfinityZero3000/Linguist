<?php

namespace Tests\Feature\NoSql;

use App\Services\CassandraService;
use App\Services\GraphSyncService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class NosqlOpsTest extends TestCase
{
    /** @return array<string,bool> lệnh sync => có chạy theo cấu hình hiện tại không */
    private function syncCommandsDue(): array
    {
        // withSchedule() chỉ đăng ký lịch khi Artisan khởi động (test HTTP không làm bước này).
        Artisan::all();

        $due = [];
        foreach (app(Schedule::class)->events() as $event) {
            foreach (['nosql:index-search', 'nosql:sync-graph'] as $command) {
                if (str_contains((string) $event->command, $command)) {
                    $due[$command] = $event->filtersPass($this->app);
                }
            }
        }

        return $due;
    }

    public function test_sync_commands_are_scheduled_only_when_flag_is_on(): void
    {
        config(['services.nosql.sync_schedule' => false]);
        $this->assertSame(['nosql:index-search' => false, 'nosql:sync-graph' => false], $this->syncCommandsDue());

        config(['services.nosql.sync_schedule' => true]);
        $this->assertSame(['nosql:index-search' => true, 'nosql:sync-graph' => true], $this->syncCommandsDue());
    }

    public function test_status_reports_ok_when_all_four_stores_answer(): void
    {
        Http::fake(['*' => Http::response(['status' => 'green'])]);
        Redis::shouldReceive('connection')->andReturn(Mockery::mock(['command' => true]));
        $this->mock(GraphSyncService::class, fn (MockInterface $m) => $m->shouldReceive('lessonPath')->with(0)->andReturn(['prerequisites' => [], 'related_vocabulary' => []]));
        $this->mock(CassandraService::class, fn (MockInterface $m) => $m->shouldReceive('ping')->andReturn(true));

        $this->artisan('nosql:status')
            ->expectsOutputToContain('MongoDB        OK')
            ->expectsOutputToContain('Redis          OK')
            ->expectsOutputToContain('Elasticsearch  OK')
            ->expectsOutputToContain('Neo4j          OK')
            ->expectsOutputToContain('Cassandra      OK')
            ->assertSuccessful();
    }

    public function test_status_fails_and_names_the_store_that_is_down(): void
    {
        Http::fake(['*' => Http::response('down', 503)]);
        Redis::shouldReceive('connection')->andThrow(new \RuntimeException('redis down'));
        $this->mock(GraphSyncService::class, fn (MockInterface $m) => $m->shouldReceive('lessonPath')->andReturn(null));
        $this->mock(CassandraService::class, fn (MockInterface $m) => $m->shouldReceive('ping')->andThrow(new \RuntimeException('cassandra down')));

        $this->artisan('nosql:status')
            ->expectsOutputToContain('Redis          DOWN')
            ->expectsOutputToContain('Elasticsearch  DOWN')
            ->expectsOutputToContain('Neo4j          DOWN')
            ->expectsOutputToContain('Cassandra      DOWN')
            ->assertFailed();
    }
}
