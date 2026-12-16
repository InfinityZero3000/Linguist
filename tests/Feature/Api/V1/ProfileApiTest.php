<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Tests\TestCase;

class ProfileApiTest extends TestCase
{
    public function test_login_returns_account_timestamps(): void
    {
        $user = User::factory()->create(['password' => 'password']);

        $data = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])
            ->assertOk()->json('data');

        $this->assertNotNull($data['createdAt']);
        $this->assertNotNull($data['lastLoginAt']);
    }

    public function test_authenticated_user_can_update_profile_password_and_delete_account(): void
    {
        $user = User::factory()->create(['password' => 'password']);
        $this->actingAs($user);

        $this->putJson('/api/v1/profile', ['name' => 'Updated'])
            ->assertOk()->assertJsonPath('data.name', 'Updated');
        $this->putJson('/api/v1/profile/password', [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertNoContent();
        $this->deleteJson('/api/v1/profile', ['password' => 'new-password'])
            ->assertNoContent();

        $this->assertDatabaseHas('users', ['id' => $user->id, 'name' => 'Deleted user']);
    }

    public function test_learner_account_deletion_still_confirms_the_current_password(): void
    {
        $user = User::factory()->create(['password' => 'password']);
        $this->actingAs($user);

        $this->deleteJson('/api/v1/profile')->assertStatus(422)->assertJsonValidationErrors('password');
        $this->deleteJson('/api/v1/profile', ['password' => 'wrong-password'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->assertDatabaseHas('users', ['id' => $user->id, 'name' => $user->name]);

        $this->deleteJson('/api/v1/profile', ['password' => 'password'])->assertNoContent();
        $this->assertDatabaseHas('users', ['id' => $user->id, 'name' => 'Deleted user']);
    }

    public function test_guest_gets_401_on_profile_routes(): void
    {
        $this->putJson('/api/v1/profile', ['name' => 'Updated'])->assertUnauthorized();
        $this->putJson('/api/v1/profile/password', [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertUnauthorized();
        $this->deleteJson('/api/v1/profile', ['password' => 'password'])->assertUnauthorized();
    }
}
