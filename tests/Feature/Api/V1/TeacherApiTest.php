<?php

namespace Tests\Feature\Api\V1;

use App\Models\AlertRule;
use App\Models\Assignment;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\LearningEvent;
use App\Models\Lesson;
use App\Models\OperationsAudit;
use App\Models\Progress;
use App\Models\Role;
use App\Models\SupervisionAlert;
use App\Models\TeacherAssignment;
use App\Models\User;
use App\Models\Vocabulary;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class TeacherApiTest extends TestCase
{
    public function test_teacher_only_sees_assigned_learners_and_can_resolve_their_alert(): void
    {
        $this->seed();
        $teacher = $this->user('teacher');
        $learner = $this->user('learner');
        $other = $this->user('learner');
        TeacherAssignment::create(['teacher_id' => $teacher->id, 'learner_id' => $learner->id, 'assigned_at' => now()]);
        $rule = AlertRule::create(['rule_key' => 'inactivity', 'version' => 1, 'enabled' => true, 'parameters' => []]);
        $alert = SupervisionAlert::create([
            'learner_id' => $learner->id, 'alert_rule_id' => $rule->id, 'rule_key' => 'inactivity',
            'rule_version' => 1, 'fingerprint' => 'one', 'active_fingerprint' => 'one',
            'severity' => 'warning', 'evidence' => [['days' => 7]], 'state' => 'open', 'detected_at' => now(),
        ]);

        $this->actingAs($teacher)->getJson('/api/v1/teacher/learners')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $learner->id);
        $this->getJson("/api/v1/teacher/learners/{$other->id}/evidence")->assertForbidden();
        $this->withHeader('X-Request-ID', (string) Str::uuid())
            ->postJson("/api/v1/teacher/alerts/{$alert->id}/resolve", [
                'resolution_code' => 'teacher_reviewed',
            ])->assertOk()->assertJsonPath('data.state', 'resolved');
        $this->assertNull($alert->fresh()->active_fingerprint);
    }

    public function test_learner_cannot_use_teacher_api(): void
    {
        $this->seed();
        $this->actingAs($this->user('learner'))->getJson('/api/v1/teacher/learners')->assertForbidden();
    }

    public function test_super_admin_evidence_access_requires_reason_fresh_id_and_audit(): void
    {
        $this->seed();
        $learner = $this->user('learner');
        $admin = $this->user('admin');
        $superAdmin = $this->user('super_admin');
        LearningEvent::create([
            'user_id' => $learner->id,
            'event_type' => 'answer_submitted',
            'response' => 'hello',
            'occurred_at' => now('UTC'),
        ]);
        $uri = "/api/v1/admin/users/{$learner->id}/evidence";

        $this->actingAs($admin)->postJson($uri, ['reason' => 'Support review'])->assertForbidden();
        $this->actingAs($superAdmin)->withHeader('X-Request-ID', (string) Str::uuid())
            ->postJson($uri, [])->assertUnprocessable();

        $requestId = (string) Str::uuid();
        $this->withHeader('X-Request-ID', $requestId)->postJson($uri, ['reason' => 'Investigate learning alert'])
            ->assertOk()->assertJsonPath('data.0.response', 'hello');
        $audit = OperationsAudit::query()->where('request_id', $requestId)->firstOrFail();
        $this->assertSame('learning_evidence.viewed', $audit->action);
        $this->assertSame((string) $learner->id, $audit->target_id);
        $this->assertSame('Investigate learning alert', $audit->context['reason']);

        $this->withHeader('X-Request-ID', $requestId)->postJson($uri, ['reason' => 'Investigate learning alert'])
            ->assertConflict();
        $this->assertSame(1, OperationsAudit::query()->where('request_id', $requestId)->count());
    }

    public function test_assignment_requires_exactly_one_target(): void
    {
        $this->seed();
        $teacher = $this->user('teacher');
        $learner = $this->user('learner');
        TeacherAssignment::create(['teacher_id' => $teacher->id, 'learner_id' => $learner->id, 'assigned_at' => now()]);
        $course = Course::create(['title' => 'Course', 'slug' => 'teacher-course', 'status' => 'published']);
        $lesson = Lesson::create(['course_id' => $course->id, 'title' => 'Lesson', 'slug' => 'teacher-lesson']);
        $word = Vocabulary::create(['lesson_id' => $lesson->id, 'word' => 'hello', 'meaning' => 'xin chào']);

        $this->actingAs($teacher)->withHeader('X-Request-ID', (string) Str::uuid())
            ->postJson('/api/v1/teacher/assignments', [
                'learner_id' => $learner->id,
                'lesson_id' => $lesson->id,
                'vocabulary_id' => $word->id,
            ])->assertUnprocessable();
    }

    public function test_teacher_cannot_attach_a_note_to_another_learners_alert(): void
    {
        $this->seed();
        $teacher = $this->user('teacher');
        $learner = $this->user('learner');
        $other = $this->user('learner');
        TeacherAssignment::create(['teacher_id' => $teacher->id, 'learner_id' => $learner->id, 'assigned_at' => now()]);
        $rule = AlertRule::create(['rule_key' => 'inactivity', 'version' => 1, 'enabled' => true, 'parameters' => []]);
        $alert = SupervisionAlert::create([
            'learner_id' => $other->id, 'alert_rule_id' => $rule->id, 'rule_key' => 'inactivity',
            'rule_version' => 1, 'fingerprint' => 'other', 'active_fingerprint' => 'other',
            'severity' => 'warning', 'evidence' => [], 'state' => 'open', 'detected_at' => now(),
        ]);

        $this->actingAs($teacher)->postJson('/api/v1/teacher/intervention-notes', [
            'learner_id' => $learner->id,
            'supervision_alert_id' => $alert->id,
            'note' => 'Cross-scope note',
        ])->assertUnprocessable();
        $this->assertDatabaseCount('intervention_notes', 0);
    }

    public function test_teacher_can_update_only_their_unfinished_assignment(): void
    {
        $this->seed();
        $teacher = $this->user('teacher');
        $otherTeacher = $this->user('teacher');
        $learner = $this->user('learner');
        TeacherAssignment::create(['teacher_id' => $teacher->id, 'learner_id' => $learner->id, 'assigned_at' => now()]);
        $course = Course::create(['title' => 'Course', 'slug' => 'assignment-course']);
        $lesson = Lesson::create(['course_id' => $course->id, 'title' => 'Lesson', 'slug' => 'assignment-lesson']);
        $assignment = Assignment::create([
            'teacher_id' => $teacher->id, 'learner_id' => $learner->id,
            'lesson_id' => $lesson->id, 'status' => 'pending',
        ]);

        $this->actingAs($otherTeacher)->withHeader('X-Request-ID', (string) Str::uuid())
            ->putJson("/api/v1/teacher/assignments/{$assignment->id}", [
                'status' => 'cancelled',
            ])->assertForbidden();
        $this->actingAs($teacher)->withHeader('X-Request-ID', (string) Str::uuid())
            ->putJson("/api/v1/teacher/assignments/{$assignment->id}", [
                'status' => 'in_progress', 'instructions' => 'Focus on recall',
            ])->assertOk()->assertJsonPath('data.status', 'in_progress');
    }

    public function test_alert_resolution_is_idempotent_and_audited(): void
    {
        $this->seed();
        $teacher = $this->user('teacher');
        $learner = $this->user('learner');
        TeacherAssignment::create(['teacher_id' => $teacher->id, 'learner_id' => $learner->id, 'assigned_at' => now()]);
        $rule = AlertRule::create(['rule_key' => 'inactivity', 'version' => 1, 'enabled' => true, 'parameters' => []]);
        $alert = SupervisionAlert::create([
            'learner_id' => $learner->id, 'alert_rule_id' => $rule->id, 'rule_key' => 'inactivity',
            'rule_version' => 1, 'fingerprint' => 'one', 'active_fingerprint' => 'one',
            'severity' => 'warning', 'evidence' => [], 'state' => 'open', 'detected_at' => now(),
        ]);
        $requestId = (string) Str::uuid();
        $payload = ['resolution_code' => 'teacher_reviewed'];

        $this->actingAs($teacher)->withHeader('X-Request-ID', $requestId)
            ->postJson("/api/v1/teacher/alerts/{$alert->id}/resolve", $payload)
            ->assertOk()->assertJsonPath('data.state', 'resolved');
        $this->withHeader('X-Request-ID', $requestId)
            ->postJson("/api/v1/teacher/alerts/{$alert->id}/resolve", $payload)
            ->assertOk()->assertJsonPath('data.state', 'resolved');
        $this->assertSame(1, OperationsAudit::query()->where('request_id', $requestId)
            ->where('action', 'alert.resolved')->count());

        $this->withHeader('X-Request-ID', $requestId)
            ->postJson("/api/v1/teacher/alerts/{$alert->id}/resolve", ['resolution_code' => 'different_code'])
            ->assertConflict();
    }

    public function test_intervention_note_creation_is_idempotent_and_audited(): void
    {
        $this->seed();
        $teacher = $this->user('teacher');
        $learner = $this->user('learner');
        TeacherAssignment::create(['teacher_id' => $teacher->id, 'learner_id' => $learner->id, 'assigned_at' => now()]);
        $requestId = (string) Str::uuid();
        $payload = ['learner_id' => $learner->id, 'note' => 'Focus on pronunciation.'];

        $first = $this->actingAs($teacher)->withHeader('X-Request-ID', $requestId)
            ->postJson('/api/v1/teacher/intervention-notes', $payload)
            ->assertCreated()->json('data.id');
        $this->withHeader('X-Request-ID', $requestId)
            ->postJson('/api/v1/teacher/intervention-notes', $payload)
            ->assertCreated()->assertJsonPath('data.id', $first);
        $this->assertDatabaseCount('intervention_notes', 1);
        $this->assertSame(1, OperationsAudit::query()->where('request_id', $requestId)
            ->where('action', 'intervention_note.created')->count());

        $this->withHeader('X-Request-ID', $requestId)
            ->postJson('/api/v1/teacher/intervention-notes', ['learner_id' => $learner->id, 'note' => 'Different note.'])
            ->assertConflict();
    }

    public function test_cannot_assign_draft_lesson_orphan_vocabulary_or_past_due_date(): void
    {
        $this->seed();
        $teacher = $this->user('teacher');
        $learner = $this->user('learner');
        TeacherAssignment::create(['teacher_id' => $teacher->id, 'learner_id' => $learner->id, 'assigned_at' => now()]);
        $course = Course::create(['title' => 'Course', 'slug' => 'validation-course', 'status' => 'published']);
        $draftLesson = Lesson::create(['course_id' => $course->id, 'title' => 'Draft', 'slug' => 'draft-lesson']);
        $publishedLesson = Lesson::create([
            'course_id' => $course->id, 'title' => 'Published', 'slug' => 'published-lesson', 'status' => 'published',
        ]);
        $orphanWord = Vocabulary::create(['word' => 'orphan', 'meaning' => 'không có bài học']);
        $wordInDraftLesson = Vocabulary::create(['lesson_id' => $draftLesson->id, 'word' => 'draftword', 'meaning' => 'nháp']);
        $wordInPublishedLesson = Vocabulary::create(['lesson_id' => $publishedLesson->id, 'word' => 'ready', 'meaning' => 'sẵn sàng']);

        $client = $this->actingAs($teacher);

        $client->withHeader('X-Request-ID', (string) Str::uuid())
            ->postJson('/api/v1/teacher/assignments', ['learner_id' => $learner->id, 'lesson_id' => $draftLesson->id])
            ->assertUnprocessable();
        $client->withHeader('X-Request-ID', (string) Str::uuid())
            ->postJson('/api/v1/teacher/assignments', ['learner_id' => $learner->id, 'vocabulary_id' => $orphanWord->id])
            ->assertUnprocessable();
        $client->withHeader('X-Request-ID', (string) Str::uuid())
            ->postJson('/api/v1/teacher/assignments', ['learner_id' => $learner->id, 'vocabulary_id' => $wordInDraftLesson->id])
            ->assertUnprocessable();
        $client->withHeader('X-Request-ID', (string) Str::uuid())
            ->postJson('/api/v1/teacher/assignments', [
                'learner_id' => $learner->id, 'lesson_id' => $publishedLesson->id, 'due_at' => now()->subDay()->toISOString(),
            ])->assertUnprocessable();
        $this->assertDatabaseCount('assignments', 0);

        $client->withHeader('X-Request-ID', (string) Str::uuid())
            ->postJson('/api/v1/teacher/assignments', [
                'learner_id' => $learner->id, 'vocabulary_id' => $wordInPublishedLesson->id, 'due_at' => now()->addDays(3)->toISOString(),
            ])->assertCreated();
        $this->assertDatabaseCount('assignments', 1);
    }

    public function test_teacher_progress_summary_reuses_learner_summary_and_surfaces_overdue_assignment(): void
    {
        $this->seed();
        $teacher = $this->user('teacher');
        $learner = $this->user('learner');
        TeacherAssignment::create(['teacher_id' => $teacher->id, 'learner_id' => $learner->id, 'assigned_at' => now()]);
        $course = Course::create(['title' => 'Course', 'slug' => 'progress-course', 'status' => 'published']);
        $doneLesson = Lesson::create([
            'course_id' => $course->id, 'title' => 'Done', 'slug' => 'done-lesson', 'status' => 'published', 'sort_order' => 1,
        ]);
        $nextLesson = Lesson::create([
            'course_id' => $course->id, 'title' => 'Next up', 'slug' => 'next-lesson', 'status' => 'published', 'sort_order' => 2,
        ]);
        Enrollment::create(['user_id' => $learner->id, 'course_id' => $course->id, 'status' => 'active', 'enrolled_at' => now()]);
        Progress::create(['user_id' => $learner->id, 'lesson_id' => $doneLesson->id, 'completed_at' => now()]);
        $overdue = Assignment::create([
            'teacher_id' => $teacher->id, 'learner_id' => $learner->id, 'lesson_id' => $nextLesson->id,
            'status' => 'pending', 'due_at' => now()->subDay(),
        ]);

        $response = $this->actingAs($teacher)->getJson("/api/v1/teacher/learners/{$learner->id}/progress")
            ->assertOk()
            ->assertJsonPath('data.type', 'teacher_progress')
            ->assertJsonPath('data.learner_id', $learner->id)
            ->assertJsonPath('data.courses.0.next_lesson.id', $nextLesson->id)
            ->assertJsonPath('data.overdue_assignments.0.id', $overdue->id);
        $this->assertArrayHasKey('fsrs', $response->json('data'));
        $this->assertArrayHasKey('quiz_performance', $response->json('data'));
        $this->assertArrayHasKey('listening', $response->json('data'));
    }

    public function test_teacher_sees_assignment_outcome_after_learner_completes_session(): void
    {
        $this->seed();
        $teacher = $this->user('teacher');
        $learner = $this->user('learner');
        TeacherAssignment::create(['teacher_id' => $teacher->id, 'learner_id' => $learner->id, 'assigned_at' => now()]);
        $course = Course::create(['title' => 'Course', 'slug' => 'outcome-course', 'status' => 'published']);
        $lesson = Lesson::create([
            'course_id' => $course->id, 'title' => 'Lesson', 'slug' => 'outcome-lesson', 'status' => 'published',
        ]);
        $word = Vocabulary::create(['lesson_id' => $lesson->id, 'word' => 'hello', 'meaning' => 'xin chào']);
        $assignment = Assignment::create([
            'teacher_id' => $teacher->id, 'learner_id' => $learner->id, 'lesson_id' => $lesson->id, 'status' => 'pending',
        ]);

        $sessionId = $this->actingAs($learner)->withHeader('X-Request-ID', (string) Str::uuid())
            ->postJson('/api/v1/learning/sessions', ['assignment_id' => $assignment->id])
            ->assertCreated()->json('data.id');
        $this->actingAs($teacher)->getJson('/api/v1/teacher/assignments')
            ->assertOk()->assertJsonPath('data.0.status', 'in_progress');

        $this->actingAs($learner)->withHeader('X-Request-ID', (string) Str::uuid())
            ->postJson("/api/v1/learning/sessions/{$sessionId}/attempts", [
                'activity_id' => "vocabulary:{$word->id}", 'answer' => 'xin chào', 'duration_ms' => 1000, 'hint_count' => 0,
            ])->assertOk();
        $this->withHeader('X-Request-ID', (string) Str::uuid())
            ->postJson("/api/v1/learning/sessions/{$sessionId}/complete")->assertOk();

        $response = $this->actingAs($teacher)->getJson('/api/v1/teacher/assignments')->assertOk()
            ->assertJsonPath('data.0.status', 'completed')
            ->assertJsonPath('data.0.effective_status', 'completed');
        $this->assertNotNull($response->json('data.0.completed_at'));
    }

    public function test_assignment_reports_overdue_effective_status_without_mutating_stored_status(): void
    {
        $this->seed();
        $teacher = $this->user('teacher');
        $learner = $this->user('learner');
        TeacherAssignment::create(['teacher_id' => $teacher->id, 'learner_id' => $learner->id, 'assigned_at' => now()]);
        $course = Course::create(['title' => 'Course', 'slug' => 'overdue-course', 'status' => 'published']);
        $lesson = Lesson::create([
            'course_id' => $course->id, 'title' => 'Lesson', 'slug' => 'overdue-lesson', 'status' => 'published',
        ]);
        $assignment = Assignment::create([
            'teacher_id' => $teacher->id, 'learner_id' => $learner->id, 'lesson_id' => $lesson->id,
            'status' => 'pending', 'due_at' => now()->subDay(),
        ]);

        $this->actingAs($teacher)->getJson('/api/v1/teacher/assignments')->assertOk()
            ->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.0.effective_status', 'overdue');
        $this->assertDatabaseHas('assignments', ['id' => $assignment->id, 'status' => 'pending']);
    }

    public function test_assignments_and_alerts_support_status_filter_and_pagination(): void
    {
        $this->seed();
        $teacher = $this->user('teacher');
        $learner = $this->user('learner');
        TeacherAssignment::create(['teacher_id' => $teacher->id, 'learner_id' => $learner->id, 'assigned_at' => now()]);
        $course = Course::create(['title' => 'Course', 'slug' => 'filter-course', 'status' => 'published']);
        // One active assignment per (teacher, learner, lesson): give each status its own lesson.
        foreach (['pending', 'in_progress', 'cancelled'] as $status) {
            $lesson = Lesson::create([
                'course_id' => $course->id, 'title' => "Lesson {$status}", 'slug' => "filter-lesson-{$status}", 'status' => 'published',
            ]);
            Assignment::create([
                'teacher_id' => $teacher->id, 'learner_id' => $learner->id, 'lesson_id' => $lesson->id, 'status' => $status,
            ]);
        }
        $rule = AlertRule::create(['rule_key' => 'inactivity', 'version' => 1, 'enabled' => true, 'parameters' => []]);
        SupervisionAlert::create([
            'learner_id' => $learner->id, 'alert_rule_id' => $rule->id, 'rule_key' => 'inactivity', 'rule_version' => 1,
            'fingerprint' => 'open-one', 'active_fingerprint' => 'open-one', 'severity' => 'warning',
            'evidence' => [], 'state' => 'open', 'detected_at' => now(),
        ]);
        SupervisionAlert::create([
            'learner_id' => $learner->id, 'alert_rule_id' => $rule->id, 'rule_key' => 'inactivity', 'rule_version' => 1,
            'fingerprint' => 'resolved-one', 'active_fingerprint' => null, 'severity' => 'warning',
            'evidence' => [], 'state' => 'resolved', 'detected_at' => now(),
        ]);

        $client = $this->actingAs($teacher);
        $client->getJson('/api/v1/teacher/assignments?status=pending')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 1);
        $client->getJson('/api/v1/teacher/assignments?per_page=1')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.total', 3)->assertJsonPath('meta.last_page', 3);
        $client->getJson('/api/v1/teacher/alerts?state=open')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.state', 'open');
    }

    public function test_assignments_and_learners_lists_do_not_issue_a_query_per_row(): void
    {
        $this->seed();
        $teacher = $this->user('teacher');
        $course = Course::create(['title' => 'Course', 'slug' => 'nplus1-course', 'status' => 'published']);
        $count = function (int $learners) use ($teacher, $course): array {
            for ($i = 0; $i < $learners; $i++) {
                $learner = $this->user('learner');
                TeacherAssignment::create(['teacher_id' => $teacher->id, 'learner_id' => $learner->id, 'assigned_at' => now()]);
                $lesson = Lesson::create([
                    'course_id' => $course->id, 'title' => "L{$learner->id}", 'slug' => "nplus1-{$learner->id}", 'status' => 'published',
                ]);
                Assignment::create([
                    'teacher_id' => $teacher->id, 'learner_id' => $learner->id, 'lesson_id' => $lesson->id, 'status' => 'pending',
                ]);
            }
            $this->actingAs($teacher);
            $measure = function (string $url): int {
                DB::flushQueryLog();
                DB::enableQueryLog();
                $this->getJson($url)->assertOk();

                return count(DB::getQueryLog());
            };

            return [$measure('/api/v1/teacher/assignments'), $measure('/api/v1/teacher/learners')];
        };

        $few = $count(2);
        $many = $count(6);

        $this->assertSame($few, $many, 'Query count must not grow with the number of rows.');
    }

    public function test_teacher_a_cannot_see_teacher_b_learner_data(): void
    {
        $this->seed();
        $teacherA = $this->user('teacher');
        $teacherB = $this->user('teacher');
        $learnerA = $this->user('learner');
        TeacherAssignment::create(['teacher_id' => $teacherA->id, 'learner_id' => $learnerA->id, 'assigned_at' => now()]);
        $course = Course::create(['title' => 'Course', 'slug' => 'scope-course', 'status' => 'published']);
        $lesson = Lesson::create([
            'course_id' => $course->id, 'title' => 'Lesson', 'slug' => 'scope-lesson', 'status' => 'published',
        ]);
        $assignment = Assignment::create([
            'teacher_id' => $teacherA->id, 'learner_id' => $learnerA->id, 'lesson_id' => $lesson->id, 'status' => 'pending',
        ]);
        $rule = AlertRule::create(['rule_key' => 'inactivity', 'version' => 1, 'enabled' => true, 'parameters' => []]);
        SupervisionAlert::create([
            'learner_id' => $learnerA->id, 'alert_rule_id' => $rule->id, 'rule_key' => 'inactivity', 'rule_version' => 1,
            'fingerprint' => 'scope-one', 'active_fingerprint' => 'scope-one', 'severity' => 'warning',
            'evidence' => [], 'state' => 'open', 'detected_at' => now(),
        ]);

        $client = $this->actingAs($teacherB);
        $client->getJson('/api/v1/teacher/learners')->assertOk()->assertJsonCount(0, 'data');
        $client->getJson("/api/v1/teacher/learners/{$learnerA->id}/progress")->assertForbidden();
        $client->getJson("/api/v1/teacher/learners/{$learnerA->id}/evidence")->assertForbidden();
        $client->getJson('/api/v1/teacher/assignments')->assertOk()->assertJsonCount(0, 'data');
        $client->getJson('/api/v1/teacher/alerts')->assertOk()->assertJsonCount(0, 'data');
        $client->withHeader('X-Request-ID', (string) Str::uuid())
            ->putJson("/api/v1/teacher/assignments/{$assignment->id}", ['status' => 'cancelled'])
            ->assertForbidden();
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role_id' => Role::where('slug', $role)->value('id')]);
    }
}
