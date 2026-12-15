<?php

namespace Tests\Feature\Api\V1;

use App\Models\AlertRule;
use App\Models\Role;
use App\Models\SupervisionAlert;
use App\Models\User;
use Tests\TestCase;

class AdminContentOperationsApiTest extends TestCase
{
    public function test_notifications_never_serialize_learner_identity_or_evidence(): void
    {
        $this->seed();
        $learner = $this->user('learner');
        $rule = AlertRule::create(['rule_key' => 'low_mastery', 'version' => 1, 'enabled' => true, 'parameters' => []]);
        $alert = SupervisionAlert::create([
            'learner_id' => $learner->id,
            'alert_rule_id' => $rule->id,
            'rule_key' => 'low_mastery',
            'rule_version' => 1,
            'fingerprint' => 'privacy-test',
            'active_fingerprint' => 'privacy-test',
            'severity' => 'warning',
            'evidence' => ['response' => 'private answer'],
            'state' => 'open',
            'detected_at' => now('UTC'),
        ]);

        $response = $this->actingAs($this->user('admin'))->getJson('/api/v1/admin/notifications')
            ->assertOk()->assertJsonPath('data.0.id', $alert->id);
        $json = json_encode($response->json(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($learner->email, $json);
        $this->assertStringNotContainsString('private answer', $json);
        $this->assertStringNotContainsString('learner_id', $json);

        $this->postJson("/api/v1/admin/notifications/{$alert->id}/read")->assertOk();
        $this->assertDatabaseHas('admin_notification_reads', [
            'user_id' => auth()->id(), 'supervision_alert_id' => $alert->id,
        ]);
    }

    public function test_admin_preferences_are_private_and_validated(): void
    {
        $this->seed();
        $admin = $this->user('admin');
        $this->actingAs($admin)->getJson('/api/v1/admin/preferences')
            ->assertOk()->assertJsonPath('data.notifications.operational', true);
        $this->putJson('/api/v1/admin/preferences', [
            'notifications' => ['operational' => false],
            'ui' => ['compact_sidebar' => true],
        ])->assertOk()->assertJsonPath('data.ui.compact_sidebar', true);
        $this->assertDatabaseHas('admin_preferences', ['user_id' => $admin->id]);
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role_id' => Role::query()->where('slug', $role)->value('id')]);
    }
}
