<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Assignment;
use App\Models\InterventionNote;
use App\Models\LearningEvent;
use App\Models\Lesson;
use App\Models\OperationsAudit;
use App\Models\SupervisionAlert;
use App\Models\TeacherAssignment;
use App\Models\User;
use App\Models\Vocabulary;
use App\Services\CassandraService;
use App\Services\DashboardCache;
use App\Services\LearnerProgressSummary;
use App\Services\RealtimeNotificationService;
use App\Services\RoleStores;
use App\Services\TeacherGraph;
use App\Support\ApiResponse;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

class TeacherController extends Controller
{
    public function __construct(private TeacherGraph $graph) {}

    public function learners(Request $request): JsonResponse
    {
        $this->teacher($request);
        $perPage = min(100, max(1, $request->integer('per_page', 20)));
        $page = User::query()->whereIn('id', TeacherAssignment::query()
            ->where('teacher_id', $request->user()->id)->pluck('learner_id')->all())
            ->with('role:id,slug')->orderBy('name')
            ->paginate($perPage, ['id', 'name', 'email', 'role_id']);
        $roster = [];
        if (RoleStores::enabled()) {
            try {
                $roster = $this->graph->roster($request->user()->id, $page->pluck('id')->map(fn ($id) => (int) $id)->all());
            } catch (\Throwable) {
                logger()->warning('Teacher roster projection unavailable.');
            }
        }

        return ApiResponse::success(
            collect($page->items())->map(fn (User $learner) => ['type' => 'user', ...$learner->toArray(),
                'supervision' => $roster[$learner->id] ?? null]),
            meta: ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        );
    }

    public function learner(Request $request, User $learner): JsonResponse
    {
        $this->assigned($request, $learner);

        return ApiResponse::success([
            'type' => 'user', 'id' => $learner->id, 'name' => $learner->name, 'email' => $learner->email,
        ]);
    }

    public function progress(Request $request, User $learner, LearnerProgressSummary $summary): JsonResponse
    {
        $this->assigned($request, $learner);

        return DashboardCache::response('progress:'.$learner->id, (string) $request->user()->id, 30, function () use ($summary, $learner): JsonResponse {
            $data = $summary->build($learner);
            $data['type'] = 'teacher_progress';
            $data['learner_id'] = $learner->id;
            foreach ($data['courses'] as &$course) {
                $course['next_lesson'] = $this->nextLesson($course['units']);
            }
            unset($course);
            $data['overdue_assignments'] = Assignment::query()->where('learner_id', $learner->id)
                ->whereIn('status', ['pending', 'in_progress'])
                ->whereNotNull('due_at')->where('due_at', '<', now('UTC'))
                ->with(['lesson:id,title', 'vocabulary:id,word'])
                ->get()
                ->map(fn (Assignment $assignment): array => [
                    'id' => $assignment->id,
                    'due_at' => $assignment->due_at?->toISOString(),
                    'target' => $assignment->lesson?->title ?? $assignment->vocabulary?->word,
                ])->all();

            return ApiResponse::success($data);
        });
    }

    /**
     * First not-yet-completed lesson across a course's units, in display order.
     * Derived from the already-loaded course payload — no extra query.
     */
    private function nextLesson(array $units): ?array
    {
        foreach ($units as $unit) {
            foreach ($unit['lessons'] as $lesson) {
                if (! $lesson['completed']) {
                    return ['id' => $lesson['id'], 'title' => $lesson['title']];
                }
            }
        }

        return null;
    }

    public function evidence(Request $request, User $learner): JsonResponse
    {
        abort_if($request->user()->hasRole('super_admin'), 403, 'Use the audited operational evidence endpoint.');
        $this->assigned($request, $learner);

        return ApiResponse::success($this->evidenceData($learner));
    }

    /** Đọc timeline hoạt động theo tháng từ Cassandra (Partition Key: user_id, event_month), fallback MongoDB. */
    public function activityTimeline(Request $request, User $learner, CassandraService $cassandra): JsonResponse
    {
        abort_if($request->user()->hasRole('super_admin'), 403, 'Use the audited operational evidence endpoint.');
        $this->assigned($request, $learner);

        $data = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $month = $data['month'] ?? now('UTC')->format('Y-m');
        $limit = (int) ($data['limit'] ?? 50);

        if (config('services.nosql.role_stores') && $cassandra->isConfigured()) {
            try {
                $rows = $cassandra->recentEventsForUser((int) $learner->id, $month, $limit);

                return ApiResponse::success($rows, meta: [
                    'source' => 'cassandra',
                    'month' => $month,
                    'count' => count($rows),
                ]);
            } catch (Throwable $e) {
                report($e);
            }
        }

        $start = Carbon::createFromFormat('Y-m', $month, 'UTC')->startOfMonth();
        $end = $start->copy()->endOfMonth();
        $events = LearningEvent::query()
            ->where('user_id', $learner->id)
            ->whereBetween('occurred_at', [$start, $end])
            ->latest('occurred_at')
            ->limit($limit)
            ->get(['id', 'user_id', 'event_type', 'is_correct', 'hint_level', 'pronunciation_score', 'duration_ms', 'occurred_at']);

        return ApiResponse::success(
            $events->map(fn (LearningEvent $event) => [
                'id' => $event->id,
                'user_id' => $event->user_id,
                'event_month' => $month,
                'occurred_at' => $event->occurred_at?->toISOString(),
                'event_type' => $event->event_type,
                'is_correct' => $event->is_correct,
                'hint_level' => $event->hint_level,
                'pronunciation_score' => $event->pronunciation_score,
                'duration_ms' => $event->duration_ms,
            ])->all(),
            meta: [
                'source' => 'mongodb',
                'month' => $month,
                'count' => $events->count(),
            ]
        );
    }

    public function operationalEvidence(Request $request, User $learner): JsonResponse
    {
        abort_unless($request->user()->hasRole('super_admin'), 403);
        abort_unless($learner->hasRole('learner'), 403);
        abort_unless($request->user()->can('view-learning-evidence', $learner), 403);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $requestId = $request->header('X-Request-ID');
        validator(['request_id' => $requestId], ['request_id' => ['required', 'uuid']])->validate();
        if (OperationsAudit::query()->where('request_id', $requestId)->exists()) {
            throw new ConflictHttpException('X-Request-ID was already used. Use a fresh id for each evidence access.');
        }
        $events = $this->evidenceData($learner);
        OperationsAudit::create([
            'actor_id' => $request->user()->id,
            'action' => 'learning_evidence.viewed',
            'target_type' => 'user',
            'target_id' => (string) $learner->id,
            'request_id' => $requestId,
            'context' => [
                'reason' => $data['reason'],
                'fields' => ['id', 'event_type', 'response', 'is_correct', 'hint_level', 'pronunciation_score', 'duration_ms', 'occurred_at', 'metadata'],
            ],
            'occurred_at' => now('UTC'),
        ]);

        return ApiResponse::success($events);
    }

    private function evidenceData(User $learner): array
    {
        $events = LearningEvent::query()->where('user_id', $learner->id)->latest('occurred_at')->limit(100)->get([
            'id', 'event_type', 'response', 'is_correct', 'hint_level', 'pronunciation_score', 'duration_ms', 'occurred_at', 'metadata',
        ]);

        return $events->map(fn (LearningEvent $event) => [
            'type' => 'learning_event', ...$event->toArray(),
        ])->all();
    }

    public function alerts(Request $request): JsonResponse
    {
        $this->teacher($request);
        $learnerIds = TeacherAssignment::query()->where('teacher_id', $request->user()->id)->pluck('learner_id')->all();
        $perPage = min(100, max(1, $request->integer('per_page', 20)));
        $page = SupervisionAlert::query()->with('learner:id,name,email')
            ->whereIn('learner_id', $learnerIds)
            ->when($request->query('state'), fn ($query, $state) => $query->where('state', $state))
            ->latest('detected_at')->paginate($perPage);

        return ApiResponse::success(
            collect($page->items())->map(fn (SupervisionAlert $alert) => ['type' => 'supervision_alert', ...$alert->toArray()]),
            meta: ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        );
    }

    public function alert(Request $request, SupervisionAlert $alert): JsonResponse
    {
        $this->assigned($request, $alert->learner);

        $notes = RoleStores::enabled()
            ? RoleStores::required('Neo4j', fn () => $this->graph->notes($alert->learner_id, $alert->id))
            : $alert->interventionNotes()->get()->toArray();

        return ApiResponse::success([
            'type' => 'supervision_alert',
            ...$alert->load(['learner:id,name,email', 'assignments'])->toArray(),
            'intervention_notes' => $notes,
        ]);
    }

    public function resolve(Request $request, SupervisionAlert $alert): JsonResponse
    {
        $this->assigned($request, $alert->learner);
        $data = $request->validate([
            'resolution_code' => ['required', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        $fingerprint = $this->fingerprint(['resolve', $alert->id, $data]);
        if ($audit = $this->replay($request, 'alert.resolved', $fingerprint)) {
            return ApiResponse::success(['type' => 'supervision_alert', ...SupervisionAlert::findOrFail($audit->target_id)->toArray()]);
        }
        $resolutionNote = $data['resolution_code'].(($data['note'] ?? null) ? ': '.$data['note'] : '');

        try {
            DB::transaction(function () use ($request, $alert, $fingerprint, $resolutionNote): void {
                $locked = SupervisionAlert::query()->lockForUpdate()->findOrFail($alert->id);
                $locked->update([
                    'state' => 'resolved', 'active_fingerprint' => null, 'resolved_at' => now('UTC'),
                    'resolved_by' => $request->user()->id, 'resolution_note' => $resolutionNote,
                ]);
                $this->audit($request, 'alert.resolved', 'supervision_alert', $locked->id, $fingerprint, $locked->toArray());
            });
        } catch (QueryException $exception) {
            if (! $this->replay($request, 'alert.resolved', $fingerprint)) {
                throw $exception;
            }
        }

        return ApiResponse::success(['type' => 'supervision_alert', ...$alert->refresh()->toArray()]);
    }

    public function assignments(Request $request): JsonResponse
    {
        $this->teacher($request);
        $perPage = min(100, max(1, $request->integer('per_page', 20)));
        $page = Assignment::query()->with(['learner:id,name', 'lesson:id,title', 'vocabulary:id,word'])
            ->when(! $request->user()->hasRole('super_admin'), fn ($query) => $query
                ->where('teacher_id', $request->user()->id)
                ->whereIn('learner_id', TeacherAssignment::query()
                    ->where('teacher_id', $request->user()->id)->pluck('learner_id')->all()))
            ->when($request->query('status'), fn ($query, $status) => $query->where('status', $status))
            ->latest()->paginate($perPage);

        return ApiResponse::success(
            collect($page->items())->map(fn (Assignment $assignment) => ['type' => 'assignment', ...$assignment->toArray()]),
            meta: ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        );
    }

    public function createAssignment(Request $request): JsonResponse
    {
        $this->teacher($request);
        $data = $request->validate([
            'learner_id' => ['required', 'integer', 'exists:users,id'],
            'lesson_id' => ['nullable', 'integer', 'exists:lessons,id', 'required_without:vocabulary_id'],
            'vocabulary_id' => ['nullable', 'integer', 'exists:vocabularies,id', 'required_without:lesson_id'],
            'instructions' => ['nullable', 'string', 'max:2000'],
            'due_at' => ['nullable', 'date', 'after_or_equal:now'],
        ]);
        if (isset($data['lesson_id'], $data['vocabulary_id'])) {
            throw ValidationException::withMessages(['lesson_id' => 'Choose either a lesson or vocabulary target, not both.']);
        }
        $this->assertLearnableTarget($data);
        $learner = User::findOrFail($data['learner_id']);
        $this->assigned($request, $learner);
        $fingerprint = $this->fingerprint(['create', $data]);
        if ($audit = $this->replay($request, 'assignment.created', $fingerprint)) {
            return ApiResponse::success([
                'type' => 'assignment',
                ...Assignment::with(['learner:id,name', 'lesson:id,title', 'vocabulary:id,word'])
                    ->findOrFail($audit->target_id)->toArray(),
            ], status: 201);
        }

        try {
            $assignment = DB::transaction(function () use ($request, $data, $fingerprint): Assignment {
                $assignment = Assignment::create([
                    ...$data, 'teacher_id' => $request->user()->id, 'status' => 'pending',
                ]);
                $this->audit($request, 'assignment.created', 'assignment', $assignment->id, $fingerprint, $assignment->toArray());

                return $assignment;
            })->load(['learner:id,name', 'lesson:id,title', 'vocabulary:id,word']);
        } catch (QueryException $exception) {
            if ($audit = $this->replay($request, 'assignment.created', $fingerprint)) {
                $assignment = Assignment::with(['learner:id,name', 'lesson:id,title', 'vocabulary:id,word'])
                    ->findOrFail($audit->target_id);
            } else {
                throw $exception;
            }
        }

        app(RealtimeNotificationService::class)->publish($learner->id, [
            'title' => 'Bài tập mới từ giáo viên',
            'message' => $assignment->lesson?->title
                ? "Bạn được giao bài học: {$assignment->lesson->title}"
                : 'Bạn có một bài tập từ vựng mới.',
            'type' => 'TEACHER_ASSIGNMENT',
            'deepLink' => '/assignments',
        ]);

        return ApiResponse::success(['type' => 'assignment', ...$assignment->toArray()], status: 201);
    }

    /**
     * A lesson target must be published; a vocabulary target must belong to a published,
     * learnable lesson (not an orphan word with no lesson_id).
     */
    private function assertLearnableTarget(array $data): void
    {
        if (isset($data['lesson_id'])) {
            $published = Lesson::query()->whereKey($data['lesson_id'])->where('status', 'published')->exists();
            abort_unless($published, 422, 'Lesson must be published before it can be assigned.');
        }
        if (isset($data['vocabulary_id'])) {
            $learnable = Vocabulary::query()->whereKey($data['vocabulary_id'])
                ->whereHas('lesson', fn ($query) => $query->where('status', 'published'))
                ->exists();
            abort_unless($learnable, 422, 'Vocabulary must belong to a published lesson before it can be assigned.');
        }
    }

    public function updateAssignment(Request $request, Assignment $assignment): JsonResponse
    {
        $this->assigned($request, $assignment->learner);
        abort_unless($request->user()->hasRole('super_admin') || $assignment->teacher_id === $request->user()->id, 403);
        $data = $request->validate([
            'status' => ['sometimes', 'string', 'in:pending,in_progress,cancelled'],
            'instructions' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'due_at' => ['sometimes', 'nullable', 'date', 'after_or_equal:now'],
        ]);
        abort_if($assignment->status === 'completed', 409, 'Completed assignments cannot be changed.');
        $fingerprint = $this->fingerprint(['update', $assignment->id, $data]);
        if ($audit = $this->replay($request, 'assignment.updated', $fingerprint)) {
            $assignment = Assignment::findOrFail($audit->target_id);
        } else {
            try {
                DB::transaction(function () use ($request, $assignment, $data, $fingerprint): void {
                    $assignment->update($data);
                    $this->audit($request, 'assignment.updated', 'assignment', $assignment->id, $fingerprint, $assignment->toArray());
                });
            } catch (QueryException $exception) {
                if (! $this->replay($request, 'assignment.updated', $fingerprint)) {
                    throw $exception;
                }
                $assignment->refresh();
            }
        }

        return ApiResponse::success([
            'type' => 'assignment',
            ...$assignment->load(['learner:id,name', 'lesson:id,title', 'vocabulary:id,word'])->toArray(),
        ]);
    }

    public function note(Request $request): JsonResponse
    {
        $this->teacher($request);
        $data = $request->validate([
            'learner_id' => ['required', 'integer', 'exists:users,id'],
            'supervision_alert_id' => ['nullable', 'integer', 'exists:supervision_alerts,id'],
            'assignment_id' => ['nullable', 'integer', 'exists:assignments,id'],
            'note' => ['required', 'string', 'max:4000'],
        ]);
        $this->assigned($request, User::findOrFail($data['learner_id']));
        if (isset($data['supervision_alert_id'])) {
            abort_unless(SupervisionAlert::query()->whereKey($data['supervision_alert_id'])
                ->where('learner_id', $data['learner_id'])->exists(), 422);
        }
        if (isset($data['assignment_id'])) {
            abort_unless(Assignment::query()->whereKey($data['assignment_id'])
                ->where('learner_id', $data['learner_id'])
                ->when(! $request->user()->hasRole('super_admin'), fn ($query) => $query->where('teacher_id', $request->user()->id))
                ->exists(), 422);
        }

        if (RoleStores::enabled()) {
            // ponytail: graph-backed notes skip the audit-based idempotent replay below.
            $note = RoleStores::required('Neo4j', fn () => $this->graph->addNote([...$data, 'teacher_id' => $request->user()->id]));

            return ApiResponse::success(['type' => 'intervention_note', ...$note], status: 201);
        }

        $fingerprint = $this->fingerprint(['note', $data]);
        if ($audit = $this->replay($request, 'intervention_note.created', $fingerprint)) {
            return ApiResponse::success([
                'type' => 'intervention_note',
                ...InterventionNote::findOrFail($audit->target_id)->toArray(),
            ], status: 201);
        }

        try {
            $note = DB::transaction(function () use ($request, $data, $fingerprint): InterventionNote {
                $note = InterventionNote::create([...$data, 'teacher_id' => $request->user()->id]);
                $this->audit($request, 'intervention_note.created', 'intervention_note', $note->id, $fingerprint, $note->toArray());

                return $note;
            });
        } catch (QueryException $exception) {
            if (! $audit = $this->replay($request, 'intervention_note.created', $fingerprint)) {
                throw $exception;
            }
            $note = InterventionNote::findOrFail($audit->target_id);
        }

        return ApiResponse::success(['type' => 'intervention_note', ...$note->toArray()], status: 201);
    }

    public function notes(Request $request, User $learner): JsonResponse
    {
        $this->assigned($request, $learner);
        $teacher = $request->user()->id;
        $notes = RoleStores::enabled()
            ? RoleStores::required('Neo4j', fn () => $this->graph->notes($learner->id, null, $teacher))
            : InterventionNote::where('learner_id', $learner->id)->where('teacher_id', $teacher)->latest('id')->get();

        return ApiResponse::success($notes);
    }

    private function teacher(Request $request): void
    {
        abort_unless($request->user()->hasRole('teacher', 'super_admin'), 403);
    }

    private function assigned(Request $request, User $learner): void
    {
        $this->teacher($request);
        abort_unless($learner->hasRole('learner'), 403);
        abort_unless($request->user()->hasRole('super_admin') || TeacherAssignment::query()
            ->where('teacher_id', $request->user()->id)->where('learner_id', $learner->id)->exists(), 403);
    }

    /**
     * Shared idempotency + audit trail for every mutating teacher action (assignments, alerts,
     * intervention notes). Same X-Request-ID + same payload replays the prior result; same
     * X-Request-ID with a different payload is rejected as reuse. Mirrors the pattern in
     * Admin\UserController so replay safety is consistent across the codebase.
     */
    private function replay(Request $request, string $action, string $fingerprint): ?OperationsAudit
    {
        $requestId = $request->header('X-Request-ID');
        validator(['request_id' => $requestId], ['request_id' => ['required', 'uuid']])->validate();
        $audit = OperationsAudit::query()->where('request_id', $requestId)->first();
        if ($audit && ($audit->action !== $action || data_get($audit->context, 'fingerprint') !== $fingerprint)) {
            throw new ConflictHttpException('X-Request-ID was already used for another operation.');
        }

        return $audit;
    }

    private function audit(Request $request, string $action, string $targetType, int $targetId, string $fingerprint, array $afterState): void
    {
        OperationsAudit::create([
            'actor_id' => $request->user()->id, 'action' => $action,
            'target_type' => $targetType, 'target_id' => (string) $targetId,
            'request_id' => $request->header('X-Request-ID'),
            'context' => ['fingerprint' => $fingerprint],
            'after_state' => $afterState, 'occurred_at' => now('UTC'),
        ]);
    }

    private function fingerprint(array $payload): string
    {
        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
