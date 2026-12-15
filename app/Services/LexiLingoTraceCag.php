<?php

namespace App\Services;

use App\Models\LearningAssistanceResult;
use App\Models\LearningEvent;
use App\Models\LearningSession;
use App\Models\User;
use App\Models\UserVocabulary;
use App\Support\ExternalSubject;
use App\Support\GroqClient;
use App\Support\LexiLingoClient;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class LexiLingoTraceCag
{
    public function __construct(
        private readonly LexiLingoClient $client,
        private readonly ExternalSubject $subjects,
        private readonly GroqClient $groq,
    ) {}

    public function analyze(User $user, array $input, string $requestId): array
    {
        $session = LearningSession::query()->with(['course.level', 'lesson.vocabularies'])
            ->whereKey($input['session_id'])->where('user_id', $user->id)->first();
        if (! $session) {
            throw new HttpException(403, 'Learning session is not available to this learner.');
        }

        $fingerprint = hash_hmac('sha256', json_encode($input, JSON_THROW_ON_ERROR), config('app.key'));
        $existing = LearningAssistanceResult::query()->where('request_id', $requestId)->first();
        if ($existing) {
            if ($existing->metadata['fingerprint'] !== $fingerprint || $existing->event->user_id !== $user->id) {
                throw new ConflictHttpException('Request ID was already used with a different payload.');
            }

            return $this->payload($existing);
        }

        try {
            // Building the payload (HMAC subject, credential lookup) belongs inside
            // the try: a missing/misconfigured secret must degrade the same as an
            // unreachable upstream, not crash the learning flow with a 500.
            if ($this->groq->enabled()) {
                $result = $this->groqAnalyze($session, $input, $requestId);
                $source = 'groq';
            } else {
                $external = $this->externalPayload($user, $session, $input);
                $response = $this->client->traceCag()
                    ->withHeader('X-Request-ID', $requestId)
                    ->post('/api/v1/integrations/trace-cag/v1/analyze', $external)
                    ->throw()
                    ->json();
                if (! is_array($response)) {
                    throw new RuntimeException('TraceCAG returned invalid JSON.');
                }
                $result = $response;
                $source = 'trace_cag';
            }
            $status = 'completed';
        } catch (Throwable $exception) {
            report_if(! $exception instanceof RequestException, $exception);
            $result = $this->fallback($requestId, $input);
            $source = 'local_fallback';
            $status = 'degraded';
        }

        return DB::transaction(function () use ($user, $session, $input, $requestId, $fingerprint, $result, $source, $status): array {
            $event = LearningEvent::create([
                'learning_session_id' => $session->id,
                'user_id' => $user->id,
                'event_type' => 'ai_assistance',
                'request_id' => $requestId,
                'response' => $input['text'],
                'occurred_at' => now('UTC'),
                'metadata' => ['activity_id' => $input['activity_id'], 'input_type' => $input['input_type']],
            ]);
            $assistance = LearningAssistanceResult::create([
                'learning_event_id' => $event->id,
                'request_id' => $requestId,
                'source' => $source,
                'status' => $status,
                'schema_version' => $result['schema_version'] ?? '1.0',
                'diagnosis' => $result['diagnosis'] ?? ['codes' => [], 'summary' => ''],
                'feedback' => $result['feedback'] ?? $result['message'],
                'hints' => $result['hints'] ?? [],
                'degraded_reason' => $result['degraded'] ?? false ? 'trace_cag_unavailable' : null,
                'metadata' => [
                    'fingerprint' => $fingerprint,
                    'recommended_action' => $result['recommended_action'] ?? 'continue',
                    'message' => $result['message'] ?? '',
                ],
            ]);

            return $this->payload($assistance);
        });
    }

    private function externalPayload(User $user, LearningSession $session, array $input): array
    {
        $vocabulary = $session->lesson?->vocabularies->firstWhere('id', $this->activityVocabularyId($input['activity_id']))
            ?? $session->lesson?->vocabularies->first();
        $concepts = UserVocabulary::query()->with('vocabulary')->where('user_id', $user->id)
            ->orderByDesc('last_reviewed_at')->limit(50)->get()
            ->map(fn (UserVocabulary $card): array => [
                'code' => 'vocabulary:'.$card->vocabulary_id,
                'mastery' => min(1, max(0, ((float) $card->stability) / 30)),
            ])->all();

        return [
            'subject' => $this->subjects->for($user),
            'session_id' => (string) $session->id,
            'input_type' => $input['input_type'],
            'learner_snapshot' => [
                'learning_goal' => $session->course->title,
                'cefr_level' => in_array(strtoupper((string) $session->course->level?->slug), ['A1', 'A2', 'B1', 'B2', 'C1', 'C2'], true)
                    ? strtoupper($session->course->level->slug) : 'A1',
                'concepts' => $concepts,
                'recent_errors' => [],
            ],
            'exercise_context' => [
                'type' => $input['input_type'] === 'pronunciation' ? 'pronunciation' : 'flashcard',
                'prompt' => $vocabulary?->word ?? $session->lesson?->title ?? 'English practice',
                'expected_answer' => $vocabulary?->meaning,
                'concept_codes' => $vocabulary ? ['vocabulary:'.$vocabulary->id] : [],
            ],
            'text' => $input['text'],
        ];
    }

    /**
     * Groq path: no learner identifier leaves the app, only the exercise and the answer.
     * The model's JSON is normalised to the same shape TraceCAG returns.
     */
    private function groqAnalyze(LearningSession $session, array $input, string $requestId): array
    {
        $vocabulary = $session->lesson?->vocabularies->firstWhere('id', $this->activityVocabularyId($input['activity_id']))
            ?? $session->lesson?->vocabularies->first();
        $context = [
            'course' => $session->course->title,
            'cefr_level' => strtoupper((string) $session->course->level?->slug) ?: 'A1',
            'exercise_word' => $vocabulary?->word ?? $session->lesson?->title ?? 'English practice',
            'expected_meaning' => $vocabulary?->meaning,
            'input_type' => $input['input_type'],
            'learner_text' => $input['text'],
        ];
        $raw = $this->groq->chat([
            ['role' => 'system', 'content' => 'You are a patient English tutor. Reply with one JSON object only: '
                .'{"diagnosis":{"codes":[short snake_case strings],"summary":string},'
                .'"hints":[{"level":1-3,"text":string}],"feedback":string,'
                .'"recommended_action":"continue"|"retry"|"review_prerequisite"|"practice_pronunciation"|"ask_teacher",'
                .'"message":string}. Never reveal the expected answer outright in hints of level 1. Keep it short and encouraging.'],
            ['role' => 'user', 'content' => json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
        ], json: true, temperature: 0.3);
        $data = json_decode($raw, true);
        if (! is_array($data) || ! is_string($data['feedback'] ?? null)) {
            throw new RuntimeException('Groq returned an unusable TraceCAG response.');
        }
        $actions = ['continue', 'retry', 'review_prerequisite', 'practice_pronunciation', 'ask_teacher'];

        return [
            'schema_version' => '1.0',
            'request_id' => $requestId,
            'diagnosis' => [
                'codes' => array_values(array_filter((array) data_get($data, 'diagnosis.codes', []), 'is_string')),
                'summary' => (string) data_get($data, 'diagnosis.summary', ''),
            ],
            'hints' => collect((array) ($data['hints'] ?? []))->filter(fn ($h) => is_array($h) && is_string($h['text'] ?? null))
                ->map(fn (array $h): array => ['level' => min(3, max(1, (int) ($h['level'] ?? 1))), 'text' => $h['text']])->values()->all(),
            'feedback' => $data['feedback'],
            'recommended_action' => in_array($data['recommended_action'] ?? null, $actions, true) ? $data['recommended_action'] : 'continue',
            'message' => (string) ($data['message'] ?? ''),
            'degraded' => false,
        ];
    }

    private function fallback(string $requestId, array $input): array
    {
        $empty = trim($input['text']) === '';

        return [
            'schema_version' => '1.0',
            'request_id' => $requestId,
            'diagnosis' => ['codes' => $empty ? ['empty_answer'] : ['needs_review'], 'summary' => $empty ? 'No answer was provided.' : 'Answer saved for review.'],
            'hints' => [['level' => 1, 'text' => 'Review the prompt and try once more.']],
            'feedback' => $empty ? 'Please enter an answer.' : 'Your answer was saved. Compare it with the lesson and retry.',
            'recommended_action' => 'retry',
            'message' => 'AI feedback is temporarily unavailable; deterministic guidance is shown.',
            'degraded' => true,
            'model' => null,
        ];
    }

    private function payload(LearningAssistanceResult $result): array
    {
        return [
            'assistance' => [
                'schema_version' => $result->schema_version,
                'diagnosis' => $result->diagnosis,
                'hints' => $result->hints,
                'feedback' => $result->feedback,
                'recommended_action' => $result->metadata['recommended_action'],
                'message' => $result->metadata['message'],
                'degraded' => $result->status === 'degraded',
            ],
        ];
    }

    private function activityVocabularyId(string $activityId): ?int
    {
        return str_starts_with($activityId, 'vocabulary:') ? (int) substr($activityId, 11) : null;
    }
}
