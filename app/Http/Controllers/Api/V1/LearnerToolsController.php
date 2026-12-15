<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\MongoDocument;
use App\Models\UserVocabulary;
use App\Models\Vocabulary;
use App\Services\RealtimeNotificationService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Validator;
use MongoDB\BSON\Regex;
use MongoDB\BSON\UTCDateTime;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class LearnerToolsController extends Controller
{
    public function notifications(Request $request, RealtimeNotificationService $realtime): JsonResponse
    {
        $userId = $request->user()->id;
        $due = UserVocabulary::query()->where('user_id', $userId)
            ->where(fn ($query) => $query->whereNull('due_at')->orWhere('due_at', '<=', now('UTC')))->count();
        $key = 'fsrs-due:'.now('UTC')->toDateString();
        $items = $due > 0 ? [[
            'id' => $key, 'title' => 'Review ready',
            'message' => "Bạn có {$due} từ cần ôn hôm nay.", 'type' => 'DAILY_DUE_REMINDER',
            'deepLink' => '/flashcards', 'createdAt' => now('UTC')->startOfDay()->toISOString(),
        ]] : [];
        $read = DB::table('learner_notification_reads')->where('user_id', $userId)
            ->pluck('notification_key')->all();

        $daily = collect($items)->map(fn (array $item) => [
            ...$item, 'isRead' => in_array($item['id'], $read, true),
        ]);

        $pushed = collect($realtime->listForUser($userId));

        return ApiResponse::success($pushed->merge($daily)->values());
    }

    /**
     * Server-Sent Events stream backed by Redis list/pub-sub for instant learner notifications.
     */
    public function notificationsStream(Request $request): StreamedResponse
    {
        $userId = $request->user()->id;
        $streamKey = RealtimeNotificationService::streamKey($userId);

        return response()->stream(function () use ($streamKey): void {
            @ini_set('output_buffering', 'off');
            @ini_set('zlib.output_compression', '0');

            $started = time();
            $lastPing = 0;

            echo "event: connected\ndata: {\"status\":\"ok\"}\n\n";
            if (ob_get_level() > 0) {
                @ob_flush();
            }
            @flush();

            while (! connection_aborted() && (time() - $started) < 24) {
                try {
                    $result = Redis::blpop([$streamKey], 2);
                    if (is_array($result) && isset($result[1]) && is_string($result[1])) {
                        echo "event: notification\ndata: {$result[1]}\n\n";
                        if (ob_get_level() > 0) {
                            @ob_flush();
                        }
                        @flush();

                        continue;
                    }
                } catch (Throwable) {
                    sleep(2);
                }

                if ((time() - $lastPing) >= 10) {
                    $lastPing = time();
                    echo ": ping\n\n";
                    if (ob_get_level() > 0) {
                        @ob_flush();
                    }
                    @flush();
                }
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    public function readNotification(Request $request, string $key, RealtimeNotificationService $realtime): JsonResponse
    {
        $userId = $request->user()->id;
        if ($key === 'fsrs-due:'.now('UTC')->toDateString()) {
            $this->markRead($userId, $key);

            return ApiResponse::success(['notification_key' => $key, 'read' => true]);
        }

        abort_unless($realtime->markRead($userId, $key), 404);

        return ApiResponse::success(['notification_key' => $key, 'read' => true]);
    }

    public function readAllNotifications(Request $request, RealtimeNotificationService $realtime): JsonResponse
    {
        $userId = $request->user()->id;
        $this->markRead($userId, 'fsrs-due:'.now('UTC')->toDateString());
        $realtime->markAllRead($userId);

        return ApiResponse::success(['read' => true]);
    }

    /** Upsert keeps the (user_id, notification_key) unique index race-free; `updateOrInsert` would give ObjectId ids. */
    private function markRead(int $userId, string $key): void
    {
        $keys = ['user_id' => $userId, 'notification_key' => $key];
        $setOnInsert = DB::table('learner_notification_reads')->where($keys)->exists()
            ? [] : ['_id' => MongoDocument::nextId('learner_notification_reads')];
        DB::connection('mongodb')->getCollection('learner_notification_reads')->updateOne(
            $keys,
            ['$set' => ['read_at' => new UTCDateTime(now('UTC'))], ...($setOnInsert ? ['$setOnInsert' => $setOnInsert] : [])],
            ['upsert' => true],
        );
    }

    public function recommendations(Request $request): JsonResponse
    {
        $validated = Validator::make($request->query(), [
            'search' => ['nullable', 'string', 'max:100'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ])->validate();
        $owned = UserVocabulary::query()->where('user_id', $request->user()->id)->pluck('vocabulary_id')->all();
        $query = Vocabulary::query()->whereNotIn('id', $owned)->orderBy('word');
        if ($search = trim($validated['search'] ?? '')) {
            $query->where(fn ($q) => $q->where('word', 'like', "%{$search}%")->orWhere('meaning', 'like', "%{$search}%"));
        }

        return ApiResponse::success($query->limit($validated['per_page'] ?? 30)->get()->map(fn (Vocabulary $word) => $this->word($word)));
    }

    public function saveRecommendation(Request $request, Vocabulary $vocabulary): JsonResponse
    {
        $state = UserVocabulary::query()->firstOrCreate(
            ['user_id' => $request->user()->id, 'vocabulary_id' => $vocabulary->id],
            ['state' => 'learning', 'due_at' => now('UTC')],
        );

        return ApiResponse::success(['id' => $state->id, 'vocabulary_id' => $vocabulary->id], $state->wasRecentlyCreated ? 201 : 200);
    }

    public function importRuns(Request $request): JsonResponse
    {
        $items = DB::table('learner_import_runs')->where('user_id', $request->user()->id)
            ->latest('id')->limit(20)->get()->map(fn ($run) => [
                'id' => $run->id, 'targetSetName' => $run->target_set_name, 'status' => strtoupper($run->status),
                'totalRows' => $run->total_rows, 'createdCount' => $run->created_count, 'skippedCount' => $run->skipped_count,
                'createdAt' => $run->created_at,
            ]);

        return ApiResponse::success($items);
    }

    public function import(Request $request): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'sourceType' => ['required', 'in:PASTE,FILE'], 'targetSet.name' => ['nullable', 'string', 'max:120'],
            'rows' => ['required', 'array', 'min:1', 'max:200'], 'rows.*.word' => ['required', 'string', 'max:120'],
            'rows.*.translation' => ['required', 'string', 'max:1000'], 'rows.*.pronunciation' => ['nullable', 'string', 'max:255'],
            'rows.*.partOfSpeech' => ['nullable', 'string', 'max:80'], 'rows.*.difficulty' => ['nullable', 'in:BEGINNER,INTERMEDIATE,ADVANCED'],
            'rows.*.category' => ['nullable', 'string', 'max:80'], 'rows.*.cefrLevel' => ['nullable', 'in:A1,A2,B1,B2,C1,C2'],
            'rows.*.topicId' => ['nullable', 'integer', 'exists:topics,id'], 'rows.*.example' => ['nullable', 'string', 'max:2000'],
        ])->validate();

        $result = DB::transaction(function () use ($data, $request): array {
            $created = 0;
            $skipped = 0;
            foreach ($data['rows'] as $row) {
                $attributes = [
                    'word' => trim($row['word']), 'meaning' => trim($row['translation']),
                    'pronunciation' => $row['pronunciation'] ?? null,
                    'part_of_speech' => $row['partOfSpeech'] ?? $row['category'] ?? null,
                    'difficulty_level' => $row['difficulty'] ?? null,
                    'tags' => empty($row['cefrLevel']) ? null : [$row['cefrLevel']],
                    'topic_id' => $row['topicId'] ?? null, 'example' => $row['example'] ?? null,
                ];
                $fingerprint = hash('sha256', json_encode([
                    mb_strtolower(preg_replace('/\s+/u', ' ', $attributes['word'])),
                    mb_strtolower(preg_replace('/\s+/u', ' ', $attributes['meaning'])),
                    $attributes['topic_id'], $attributes['part_of_speech'], $attributes['difficulty_level'], $attributes['tags'],
                    $attributes['pronunciation'], $attributes['example'],
                ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
                $word = Vocabulary::query()->firstOrCreate(
                    ['import_fingerprint' => $fingerprint],
                    $attributes,
                );
                $state = UserVocabulary::query()->firstOrCreate(
                    ['user_id' => $request->user()->id, 'vocabulary_id' => $word->id],
                    ['state' => 'learning', 'due_at' => now('UTC')],
                );
                $state->wasRecentlyCreated ? $created++ : $skipped++;
            }
            $id = DB::table('learner_import_runs')->insertGetId([
                'user_id' => $request->user()->id, 'source_type' => $data['sourceType'],
                'target_set_name' => data_get($data, 'targetSet.name'), 'total_rows' => count($data['rows']),
                'created_count' => $created, 'skipped_count' => $skipped, 'status' => 'completed',
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);

            return ['id' => $id, 'createdCount' => $created, 'skippedCount' => $skipped];
        });

        return ApiResponse::success($result, 201);
    }

    public function dictionary(string $word): JsonResponse
    {
        $item = Vocabulary::query()->where('word', 'regex', new Regex('^'.preg_quote(trim($word), '/').'$', 'iu'))->first();
        if (! $item) {
            return ApiResponse::error('DICTIONARY_WORD_NOT_FOUND', 'Word is not available in the local catalog.', 404);
        }

        return ApiResponse::success([
            'firstDefinition' => $item->meaning, 'firstExample' => $item->example,
            'bestPhonetic' => $item->pronunciation, 'primaryPartOfSpeech' => $item->part_of_speech,
            'bestAudioUrl' => $item->external_audio_url,
        ]);
    }

    public function filters(): JsonResponse
    {
        return ApiResponse::success(Vocabulary::query()->whereNotNull('part_of_speech')->distinct()->orderBy('part_of_speech')->pluck('part_of_speech'));
    }

    private function word(Vocabulary $word): array
    {
        return ['id' => $word->id, 'word' => $word->word, 'translation' => $word->meaning,
            'definition' => $word->definition, 'pronunciation' => $word->pronunciation,
            'partOfSpeech' => $word->part_of_speech, 'difficulty' => $word->difficulty_level, 'example' => $word->example];
    }
}
