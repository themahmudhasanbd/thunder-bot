<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_success_returns_token_and_user_shape(): void
    {
        $user = User::create([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'secret-password',
            'role' => 'admin',
        ]);

        $response = $this->postJson('/api/login', [
            'email' => 'admin@example.com',
            'password' => 'secret-password',
        ]);

        $response->assertOk()
            ->assertJsonStructure(['token', 'user' => ['id', 'name', 'email', 'role', 'workspace_id']])
            ->assertJsonPath('user.email', 'admin@example.com')
            ->assertJsonPath('user.role', 'admin');

        $this->assertNotEmpty($response->json('token'));
        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_id' => $user->id]);
    }

    public function test_login_fails_with_wrong_password(): void
    {
        User::create([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'secret-password',
            'role' => 'admin',
        ]);

        $this->postJson('/api/login', [
            'email' => 'admin@example.com',
            'password' => 'wrong-password',
        ])->assertStatus(401);
    }

    public function test_login_fails_for_unknown_email(): void
    {
        $this->postJson('/api/login', [
            'email' => 'nobody@example.com',
            'password' => 'whatever',
        ])->assertStatus(401);
    }

    public function test_logout_revokes_token(): void
    {
        $user = User::create([
            'name' => 'Admin', 'email' => 'admin@example.com',
            'password' => 'secret-password', 'role' => 'admin',
        ]);
        $token = $user->createToken('dashboard')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/logout')
            ->assertNoContent();

        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $user->id]);

        // Drop cached guard instances so the next request re-authenticates
        // (the guard caches the resolved user per app instance in tests).
        \Illuminate\Support\Facades\Auth::forgetGuards();

        // Token no longer works
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/me')
            ->assertUnauthorized();
    }

    public function test_unauthenticated_admin_route_returns_401(): void
    {
        $this->getJson('/api/admin/workspaces')->assertUnauthorized();
    }

    public function test_me_returns_current_user(): void
    {
        $user = User::create([
            'name' => 'Client', 'email' => 'client@example.com',
            'password' => 'secret-password', 'role' => 'client',
        ]);
        $token = $user->createToken('dashboard')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('user.email', 'client@example.com');
    }
}
