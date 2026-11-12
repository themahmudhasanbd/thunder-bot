<?php

namespace Tests\Feature;

use App\Models\Page;
use App\Models\ProductSource;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DashboardAdminTest extends TestCase
{
    use RefreshDatabase;

    private function adminToken(): string
    {
        $user = User::create([
            'name' => 'Admin', 'email' => 'admin@example.com',
            'password' => 'secret', 'role' => 'admin',
        ]);

        return $user->createToken('dashboard')->plainTextToken;
    }

    private function clientToken(?string $workspaceId = null): string
    {
        $user = User::create([
            'name' => 'Client', 'email' => 'client@example.com',
            'password' => 'secret', 'role' => 'client',
            'workspace_id' => $workspaceId,
        ]);

        return $user->createToken('dashboard')->plainTextToken;
    }

    private function auth(string $token)
    {
        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    public function test_client_cannot_access_admin_routes(): void
    {
        $token = $this->clientToken();

        $this->auth($token)->getJson('/api/admin/workspaces')->assertForbidden();
        $this->auth($token)->getJson('/api/admin/adapters')->assertForbidden();
        $this->auth($token)->getJson('/api/admin/handoffs')->assertForbidden();
    }

    public function test_admin_can_crud_workspaces(): void
    {
        $token = $this->adminToken();

        $created = $this->auth($token)->postJson('/api/admin/workspaces', [
            'name' => 'Acme Shop',
            'slug' => 'acme-shop',
        ])->assertCreated()->json('workspace');

        $this->auth($token)->getJson('/api/admin/workspaces')
            ->assertOk()
            ->assertJsonFragment(['slug' => 'acme-shop']);

        $this->auth($token)->putJson('/api/admin/workspaces/'.$created['id'], [
            'name' => 'Acme Shop Ltd',
        ])->assertOk()->assertJsonPath('workspace.name', 'Acme Shop Ltd');

        $this->auth($token)->deleteJson('/api/admin/workspaces/'.$created['id'])
            ->assertNoContent();

        $this->assertDatabaseMissing('workspaces', ['slug' => 'acme-shop']);
    }

    public function test_admin_page_store_encrypts_token_server_side(): void
    {
        // Direct-token path validates against Graph before storing.
        Http::fake([
            'graph.facebook.com/v25.0/123456789/subscribed_apps*' => Http::response(['success' => true], 200),
            'graph.facebook.com/v25.0/123456789*' => Http::response(['id' => '123456789', 'name' => 'Acme Page'], 200),
        ]);

        $token = $this->adminToken();
        $workspace = Workspace::create(['name' => 'Acme', 'slug' => 'acme']);

        $response = $this->auth($token)->postJson(
            "/api/admin/workspaces/{$workspace->id}/pages",
            [
                'page_id' => '123456789',
                'name' => 'Acme Page',
                'page_token' => 'RAW-PAGE-TOKEN-SECRET',
            ]
        )->assertCreated();

        // Raw token never echoed back
        $this->assertStringNotContainsString('RAW-PAGE-TOKEN-SECRET', $response->getContent());
        $response->assertJsonPath('page.has_token', true);

        $page = Page::where('page_id', '123456789')->first();
        $this->assertNotEquals('RAW-PAGE-TOKEN-SECRET', $page->encrypted_token);
        $this->assertEquals('RAW-PAGE-TOKEN-SECRET', Crypt::decryptString($page->encrypted_token));
    }

    public function test_admin_product_source_type_validated_against_registry(): void
    {
        $token = $this->adminToken();
        $workspace = Workspace::create(['name' => 'Acme', 'slug' => 'acme']);

        // Unknown type rejected
        $this->auth($token)->postJson(
            "/api/admin/workspaces/{$workspace->id}/product-sources",
            ['name' => 'Bad Source', 'type' => 'nonexistent_backend']
        )->assertStatus(422);

        // Registered type accepted
        $this->auth($token)->postJson(
            "/api/admin/workspaces/{$workspace->id}/product-sources",
            [
                'name' => 'Catalog',
                'type' => 'manual',
                'bot_persona' => 'Friendly assistant.',
                'knowledge_base' => [['q' => 'Delivery?', 'a' => 'Yes.']],
            ]
        )->assertCreated()->assertJsonPath('product_source.type', 'manual');
    }

    public function test_adapters_endpoint_lists_registered_types(): void
    {
        $token = $this->adminToken();

        $this->auth($token)->getJson('/api/admin/adapters')
            ->assertOk()
            ->assertJsonStructure(['data' => [['type', 'label']]])
            ->assertJsonFragment(['type' => 'manual']);
    }

    public function test_handoffs_endpoint_lists_only_handed_off_conversations(): void
    {
        $token = $this->adminToken();
        $workspace = Workspace::create(['name' => 'Acme', 'slug' => 'acme']);
        $page = $workspace->pages()->create([
            'page_id' => '111', 'name' => 'P', 'encrypted_token' => Crypt::encryptString('x'),
        ]);
        $withHandoff = $page->conversations()->create([
            'psid' => 'u1', 'handoff_notes' => 'needs human',
        ]);
        $page->conversations()->create(['psid' => 'u2']);

        $response = $this->auth($token)->getJson('/api/admin/handoffs')->assertOk();

        $ids = collect($response->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($withHandoff->id));
        $this->assertEquals(1, $ids->count());
    }
}
