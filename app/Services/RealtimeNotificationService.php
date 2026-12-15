<?php

namespace App\Services;

use App\Models\MongoDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use MongoDB\BSON\UTCDateTime;
use Throwable;

/**
 * Persists learner notifications in MongoDB and fans them out to Redis for SSE delivery.
 */
class RealtimeNotificationService
{
    public const STREAM_TTL_SECONDS = 300;

    public static function streamKey(int $userId): string
    {
        return 'notifications:stream:'.config('services.nosql.space').':'.$userId;
    }

    public static function channel(int $userId): string
    {
        return 'learner:'.config('services.nosql.space').':'.$userId.':notifications';
    }

    /**
     * Store notification in MongoDB and push to Redis for active SSE listeners.
     *
     * @param  array{title: string, message: string, type?: string, deepLink?: string}  $data
     * @return array<string, mixed>
     */
    public function publish(int $userId, array $data): array
    {
        $now = now('UTC');
        $key = 'notif-'.Str::uuid()->toString();
        $payload = [
            'id' => $key,
            'title' => $data['title'],
            'message' => $data['message'],
            'type' => $data['type'] ?? 'SYSTEM',
            'deepLink' => $data['deepLink'] ?? '/dashboard',
            'createdAt' => $now->toISOString(),
            'isRead' => false,
        ];

        try {
            DB::connection('mongodb')->getCollection('learner_notifications')->insertOne([
                '_id' => MongoDocument::nextId('learner_notifications'),
                'notification_key' => $key,
                'user_id' => $userId,
                'title' => $payload['title'],
                'message' => $payload['message'],
                'type' => $payload['type'],
                'deep_link' => $payload['deepLink'],
                'read_at' => null,
                'created_at' => new UTCDateTime($now),
            ]);
        } catch (Throwable $exception) {
            logger()->warning('Failed to persist learner notification', ['error' => $exception->getMessage()]);
        }

        try {
            $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $streamKey = self::streamKey($userId);
            Redis::rpush($streamKey, $encoded);
            Redis::expire($streamKey, self::STREAM_TTL_SECONDS);
            Redis::publish(self::channel($userId), $encoded);
        } catch (Throwable $exception) {
            logger()->warning('Failed to push realtime notification to Redis', ['error' => $exception->getMessage()]);
        }

        return $payload;
    }

    /**
     * Fetch recent persisted notifications for a learner.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listForUser(int $userId, int $limit = 20): array
    {
        try {
            $cursor = DB::connection('mongodb')->getCollection('learner_notifications')->find(
                ['user_id' => $userId],
                ['sort' => ['created_at' => -1], 'limit' => $limit],
            );

            $items = [];
            foreach ($cursor as $doc) {
                $createdAt = $doc['created_at'] ?? null;
                $items[] = [
                    'id' => (string) ($doc['notification_key'] ?? ''),
                    'title' => (string) ($doc['title'] ?? 'Thông báo'),
                    'message' => (string) ($doc['message'] ?? ''),
                    'type' => (string) ($doc['type'] ?? 'SYSTEM'),
                    'deepLink' => (string) ($doc['deep_link'] ?? '/dashboard'),
                    'createdAt' => $createdAt instanceof UTCDateTime
                        ? $createdAt->toDateTime()->format(DATE_ATOM)
                        : now('UTC')->toISOString(),
                    'isRead' => ($doc['read_at'] ?? null) !== null,
                ];
            }

            return $items;
        } catch (Throwable) {
            return [];
        }
    }

    public function markRead(int $userId, string $notificationKey): bool
    {
        try {
            $result = DB::connection('mongodb')->getCollection('learner_notifications')->updateOne(
                ['user_id' => $userId, 'notification_key' => $notificationKey],
                ['$set' => ['read_at' => new UTCDateTime(now('UTC'))]],
            );

            return $result->getMatchedCount() > 0;
        } catch (Throwable) {
            return false;
        }
    }

    public function markAllRead(int $userId): void
    {
        try {
            DB::connection('mongodb')->getCollection('learner_notifications')->updateMany(
                ['user_id' => $userId, 'read_at' => null],
                ['$set' => ['read_at' => new UTCDateTime(now('UTC'))]],
            );
        } catch (Throwable) {
            // Best-effort
        }
    }
}
