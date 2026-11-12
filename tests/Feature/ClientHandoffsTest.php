<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

/**
 * F2: GET /api/client/handoffs (client-scoped handoffs).
 * F5: unauthenticated /api/* calls return JSON 401, never a 500.
 */
class ClientHandoffsTest extends TestCase
{
    use RefreshDatabase;

    private function makeClient(string $name, string $slug): array
    {
        $ws = Workspace::create(['name' => $name, 'slug' => $slug]);
        $page = $ws->pages()->create([
            'page_id' => 'page-'.$slug, 'name' => 'Page '.$name,
            'encrypted_token' => Crypt::encryptString('tok'),
        ]);
        $user = User::create([
            'name' => 'Client', 'email' => $slug.'@example.com', 'password' => 'secret',
            'role' => 'client', 'workspace_id' => $ws->id,
        ]);

        return [$ws, $page, $user->createToken('dashboard')->plainTextToken];
    }

    public function test_client_handoffs_lists_only_own_human_conversations(): void
    {
        [$wsA, $pageA, $tokenA] = $this->makeClient('Store A', 'store-a-h');
        [$wsB, $pageB] = $this->makeClient('Store B', 'store-b-h');

        $handoffA = $pageA->conversations()->create([
            'psid' => 'user-a', 'status' => 'human', 'handoff_notes' => 'Needs help',
            'last_message_at' => now(),
        ]);
        $handoffA->messages()->create(['direction' => 'in', 'body' => 'hello']);

        // Other workspace's handoff must not leak.
        $pageB->conversations()->create([
            'psid' => 'user-b', 'status' => 'human', 'handoff_notes' => 'Other store',
        ]);
        // Non-handoff conversation of the same workspace is excluded.
        $pageA->conversations()->create(['psid' => 'user-c', 'status' => 'bot']);

        $response = $this->withHeader('Authorization', 'Bearer '.$tokenA)
            ->getJson('/api/client/handoffs');

        $response->assertOk();
        $handoffs = $response->json('data');
        $this->assertCount(1, $handoffs);
        $this->assertEquals(1, $response->json('meta.total'));
        $this->assertEquals($handoffA->id, $handoffs[0]['id']);
        $this->assertEquals('user-a', $handoffs[0]['psid']);
        $this->assertEquals('Page Store A', $handoffs[0]['page_name']);
        $this->assertEquals('human', $handoffs[0]['status']);
        $this->assertEquals('Needs help', $handoffs[0]['handoff_notes']);
        $this->assertNotNull($handoffs[0]['last_message_at']);
        $this->assertEquals(1, $handoffs[0]['message_count']);
    }

    public function test_client_handoffs_rejects_admin(): void
    {
        $admin = User::create([
            'name' => 'Admin', 'email' => 'admin-handoffs@example.com', 'password' => 'secret',
            'role' => 'admin',
        ]);
        $adminToken = $admin->createToken('dashboard')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$adminToken)
            ->getJson('/api/client/handoffs')
            ->assertForbidden();
    }

    public function test_unauthenticated_api_returns_json_401_not_500(): void
    {
        // With JSON Accept header.
        $this->getJson('/api/client/handoffs')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');

        $this->getJson('/api/client/overview')
            ->assertStatus(401)
            ->assertJson(['message' => 'Unauthenticated.']);

        // Without any Accept header (the E2E case): still JSON 401, and the
        // body must be the JSON message, not an HTML redirect/500 page.
        $this->call('GET', '/api/client/overview')
            ->assertStatus(401)
            ->assertJson(['message' => 'Unauthenticated.']);
    }
}
