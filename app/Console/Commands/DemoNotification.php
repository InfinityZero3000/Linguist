<?php

namespace App\Console\Commands;

use App\Services\RealtimeNotificationService;
use Illuminate\Console\Command;

class DemoNotification extends Command
{
    protected $signature = 'notifications:demo {userId : Learner user ID} {--title=Thông báo học tập} {--message=Bạn có bài ôn tập mới từ hệ thống!}';

    protected $description = 'Push a realtime SSE notification to a learner via MongoDB + Redis';

    public function handle(RealtimeNotificationService $service): int
    {
        $userId = (int) $this->argument('userId');
        $payload = $service->publish($userId, [
            'title' => (string) $this->option('title'),
            'message' => (string) $this->option('message'),
            'type' => 'DEMO_REALTIME',
            'deepLink' => '/flashcards',
        ]);

        $this->info("Published notification {$payload['id']} for user {$userId}.");

        return self::SUCCESS;
    }
}
