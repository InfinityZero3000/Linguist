<?php

namespace Tests\Feature\NoSql;

use App\Models\AdminPreference;
use App\Models\AuditLog;
use App\Models\InterventionNote;
use App\Models\LearningEvent;
use App\Models\OperationsAudit;
use App\Models\Role;
use App\Models\SupervisionAlert;
use App\Models\TeacherAssignment;
use App\Models\Topic;
use App\Models\User;
use App\Services\AdminStore;
use App\Services\GraphSyncService;
use App\Services\RoleStores;
use App\Services\TeacherGraph;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class RoleStoresTest extends TestCase
{
    private function user(string $role): User
    {
        return User::factory()->create(['role_id' => Role::where('slug', $role)->value('id')]);
    }

    public function test_catalog_cache_is_invalidated_and_teacher_authorization_always_runs(): void
    {
        $this->getJson('/api/v1/catalog/topics')->assertOk()->assertHeader('X-Cache', 'MISS');
        $this->getJson('/api/v1/catalog/topics')->assertHeader('X-Cache', 'HIT');
        Topic::create(['name' => 'Travel', 'slug' => 'travel']);
        $this->getJson('/api/v1/catalog/topics')->assertHeader('X-Cache', 'MISS')->assertJsonPath('data.0.name', 'Travel');
        $teacher = $this->user('teacher');
        $learner = $this->user('learner');
        $scope = TeacherAssignment::create(['teacher_id' => $teacher->id, 'learner_id' => $learner->id]);
        $url = "/api/v1/teacher/learners/$learner->id/progress";
        $this->actingAs($teacher)->getJson($url)->assertOk()->assertHeader('X-Cache', 'MISS');
        $this->getJson($url)->assertHeader('X-Cache', 'HIT');
        LearningEvent::create(['user_id' => $learner->id, 'occurred_at' => now(), 'event_type' => 'review']);
        $this->getJson($url)->assertOk()->assertHeader('X-Cache', 'MISS')->assertJsonPath('data.learner_id', $learner->id);
        $scope->delete();
        $this->getJson($url)->assertForbidden();
    }

    public function test_no_silent_mongo_write_when_admin_store_is_down(): void
    {
        config(['services.nosql.role_stores' => true]);
        Http::fake(['*' => Http::response([], 503)]);
        $this->actingAs($this->user('admin'))->putJson('/api/v1/admin/preferences', [
            'notifications' => ['operational' => true], 'ui' => ['compact_sidebar' => false],
        ])->assertStatus(503);
        $this->assertDatabaseCount('admin_preferences', 0);
    }

    public function test_live_role_stores_and_scoped_cleanup(): void
    {
        if (! env('ROLE_STORES_LIVE')) {
            $this->markTestSkipped('Set ROLE_STORES_LIVE=1 to test real Neo4j, Redis and Elasticsearch.');
        }
        $space = 'roles_test_'.Str::lower(Str::random(12));
        config(['services.nosql.role_stores' => true, 'services.nosql.space' => $space, 'cache.default' => 'redis']);
        $admin = app(AdminStore::class);
        $teacher = $this->user('teacher');
        $learner = $this->user('learner');
        $operator = $this->user('super_admin');
        $scope = TeacherAssignment::create(['teacher_id' => $teacher->id, 'learner_id' => $learner->id]);
        $alert = SupervisionAlert::create(['learner_id' => $learner->id, 'rule_key' => 'inactivity', 'detected_at' => now()]);
        OperationsAudit::create(['action' => 'lesson.created', 'occurred_at' => now(), 'actor_id' => $operator->id]);
        AuditLog::create(['action' => 'USER_LOCKED', 'resource' => 'Account']);
        try {
            InterventionNote::create([
                'teacher_id' => $teacher->id, 'learner_id' => $learner->id, 'note' => 'Đã nhập',
            ]);
            AdminPreference::create([
                'user_id' => $operator->id, 'notifications' => ['operational' => true], 'ui' => [],
            ]);
            DB::table('admin_notification_reads')->insert([
                'user_id' => $operator->id, 'supervision_alert_id' => $alert->id, 'read_at' => now(),
            ]);
            $this->artisan('nosql:sync-roles --import-legacy')->assertSuccessful();
            $this->assertSame([$alert->id], $admin->readIds($operator->id, [$alert->id]));
            $this->assertSame('Đã nhập', app(TeacherGraph::class)->notes($learner->id)[0]['note']);
            $this->actingAs($teacher)->postJson('/api/v1/teacher/intervention-notes', [
                'learner_id' => $learner->id, 'note' => 'Ôn bài', 'supervision_alert_id' => $alert->id,
            ])->assertCreated();
            $this->assertDatabaseCount('intervention_notes', 1);
            $this->getJson("/api/v1/teacher/alerts/$alert->id")->assertOk()->assertJsonPath('data.intervention_notes.0.note', 'Ôn bài');
            $this->getJson('/api/v1/teacher/learners')->assertOk()->assertJsonPath('data.0.supervision.notes', 2);
            $url = "/api/v1/teacher/learners/$learner->id/notes";
            $this->getJson($url)->assertOk()->assertJsonCount(2, 'data');
            $scope->delete();
            $this->getJson($url)->assertForbidden();
            $this->getJson('/api/v1/teacher/learners')->assertJsonCount(0, 'data');
            $prefs = ['notifications' => ['operational' => false], 'ui' => ['compact_sidebar' => true]];
            $this->actingAs($operator)->putJson('/api/v1/admin/preferences', $prefs)->assertOk();
            $this->assertDatabaseCount('admin_preferences', 1);
            $this->postJson("/api/v1/admin/notifications/$alert->id/read")->assertOk();
            $this->getJson('/api/v1/admin/notifications')->assertJsonPath('data.0.read', true);
            $this->artisan('nosql:sync-roles --import-legacy')->assertSuccessful();
            $this->getJson('/api/v1/admin/preferences')->assertOk()->assertJsonPath('data.ui.compact_sidebar', true);
            $this->getJson('/api/v1/admin/operations')->assertOk()->assertJsonPath('data.audit_summary.indexed', 2);
            $this->getJson('/api/v1/admin/operations/audit-events?action=lesson.created')->assertOk()
                ->assertJsonPath('meta.source', 'elasticsearch')->assertJsonCount(1, 'data');
            $this->getJson('/api/v1/admin/catalog/summary')->assertOk()->assertHeader('X-Cache', 'MISS');
            $this->getJson('/api/v1/admin/catalog/summary')->assertHeader('X-Cache', 'HIT');
            AuditLog::create(['action' => 'USER_UNLOCKED']);
            $this->getJson('/api/v1/admin/operations/audit-events')->assertJsonPath('meta.source', 'mongodb')->assertJsonPath('meta.total', 3);
            RoleStores::queueErasure($operator->id);
            RoleStores::queueErasure($learner->id);
            RoleStores::erasePending();
            $this->assertDatabaseCount('role_erasures', 0);
            $this->assertSame([], app(TeacherGraph::class)->notes($learner->id));
            $this->assertSame([], $admin->preferences($operator->id)['ui']);
        } finally {
            foreach (['preferences', 'reads', 'audits'] as $kind) {
                Http::delete(rtrim(config('services.elasticsearch.host'), '/').'/'.$admin->index($kind));
            }
            app(GraphSyncService::class)->client()->run('MATCH (n {space:$space}) DETACH DELETE n', compact('space'));
        }
    }
}
