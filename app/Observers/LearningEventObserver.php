<?php

namespace App\Observers;

use App\Models\LearningEvent;
use App\Services\CassandraService;
use App\Services\LeaderboardService;
use Throwable;

/** Đẩy sự kiện học vào Redis (điểm tuần, DAU) và Cassandra (timeline dạng cột). */
class LearningEventObserver
{
    /** Chỉ ghi sau khi transaction MongoDB commit: rollback/retry không để lại dữ liệu "ma". */
    public bool $afterCommit = true;

    public function __construct(
        private readonly LeaderboardService $leaderboard,
        private readonly CassandraService $cassandra,
    ) {}

    public function created(LearningEvent $event): void
    {
        $userId = $event->user_id;
        if (! $userId) {
            return;
        }

        if ($event->event_type === 'answer' && $event->is_correct === true) {
            $this->leaderboard->increment((int) $userId);
        }
        $this->leaderboard->trackActive((int) $userId);

        if (config('services.nosql.role_stores') && $this->cassandra->isConfigured()) {
            try {
                $this->cassandra->recordEvent($event);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
