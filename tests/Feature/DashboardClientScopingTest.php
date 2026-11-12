<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Page;
use App\Models\ProductSource;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

class DashboardClientScopingTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $wsA;
    private Workspace $wsB;
    private Conversation $convA;
    private Conversation $convB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wsA = Workspace::create(['name' => 'Store A', 'slug' => 'store-a']);
        $this->wsB = Workspace::create(['name' => 'Store B', 'slug' => 'store-b']);

        $pageA = $this->wsA->pages()->create([
            'page_id' => 'page-a', 'name' => 'Page A',
            'encrypted_token' => Crypt::encryptString('tok-a'),
        ]);
        $pageB = $this->wsB->pages()->create([
            'page_id' => 'page-b', 'name' => 'Page B',
            'encrypted_token' => Crypt::encryptString('tok-b'),
        ]);

        $this->wsA->productSources()->create([
            'name' => 'Catalog A', 'type' => 'manual',
            'bot_persona' => 'Persona A',
            'knowledge_base' => [['question' => 'Q?', 'answer' => 'A.']],
        ]);

        $this->convA = $pageA->conversations()->create(['psid' => 'user-a']);
        $this->convA->messages()->create([
            'direction' => 'in', 'body' => 'Hello A',
        ]);
        $this->convB = $pageB->conversations()->create(['psid' => 'user-b']);
    }

    private function tokenFor(string $email, string $workspaceId): string
    {
        $user = User::create([
            'name' => 'Client', 'email' => $email,
            'password' => 'secret', 'role' => 'client',
            'workspace_id' => $workspaceId,
        ]);

        return $user->createToken('dashboard')->plainTextToken;
    }

    private function auth(string $token)
    {
        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    public function test_client_a_cannot_read_client_b_conversation(): void
    {
        $tokenA = $this->tokenFor('a@example.com', $this->wsA->id);

        $this->auth($tokenA)
            ->getJson('/api/client/conversations/'.$this->convB->id)
            ->assertForbidden();
    }

    public function test_client_a_lists_only_own_conversations(): void
    {
        $tokenA = $this->tokenFor('a@example.com', $this->wsA->id);

        $response = $this->auth($tokenA)->getJson('/api/client/conversations')->assertOk();

        $ids = collect($response->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($this->convA->id));
        $this->assertFalse($ids->contains($this->convB->id));
    }

    public function test_client_overview_is_scoped_to_own_workspace(): void
    {
        $tokenA = $this->tokenFor('a@example.com', $this->wsA->id);

        $this->auth($tokenA)->getJson('/api/client/overview')
            ->assertOk()
            ->assertJsonPath('conversations_count', 1)
            ->assertJsonPath('messages_count', 1)
            ->assertJsonPath('product_source.name', 'Catalog A')
            ->assertJsonPath('product_source.type', 'manual');
    }

    public function test_client_can_update_own_product_source(): void
    {
        $tokenA = $this->tokenFor('a@example.com', $this->wsA->id);

        $this->auth($tokenA)->putJson('/api/client/product-source', [
            'bot_persona' => 'Updated persona for store A.',
            'knowledge_base' => [['q' => 'New Q?', 'a' => 'New A.']],
        ])->assertOk()->assertJsonPath('product_source.bot_persona', 'Updated persona for store A.');

        // Store B untouched
        $this->assertEquals(0, ProductSource::where('workspace_id', $this->wsB->id)->count());
    }

    public function test_client_without_workspace_is_rejected(): void
    {
        $user = User::create([
            'name' => 'Orphan', 'email' => 'orphan@example.com',
            'password' => 'secret', 'role' => 'client', 'workspace_id' => null,
        ]);
        $token = $user->createToken('dashboard')->plainTextToken;

        $this->auth($token)->getJson('/api/client/overview')->assertForbidden();
    }

    public function test_persona_only_update_preserves_knowledge_base(): void
    {
        // Regression: the dashboard once wiped FAQs by sending knowledge_base: []
        // (or an object map) on every save. A persona-only PUT must not touch it.
        $tokenA = $this->tokenFor('a@example.com', $this->wsA->id);
        $before = ProductSource::where('workspace_id', $this->wsA->id)->first()->knowledge_base;
        $this->assertCount(1, $before);

        $this->auth($tokenA)->putJson('/api/client/product-source', [
            'bot_persona' => 'New persona, FAQs untouched.',
        ])->assertOk()
          ->assertJsonPath('product_source.bot_persona', 'New persona, FAQs untouched.');

        $after = ProductSource::where('workspace_id', $this->wsA->id)->first()->fresh()->knowledge_base;
        $this->assertEquals($before, $after);
        $this->assertCount(1, $after);
        $this->assertSame('Q?', $after[0]['question']);
    }

    public function test_knowledge_base_array_replaces_existing_faqs(): void
    {
        $tokenA = $this->tokenFor('a@example.com', $this->wsA->id);

        $faqs = [
            ['question' => 'Q1?', 'answer' => 'A1.'],
            ['question' => 'Q2?', 'answer' => 'A2.'],
        ];

        $this->auth($tokenA)->putJson('/api/client/product-source', [
            'knowledge_base' => $faqs,
        ])->assertOk()->assertJsonPath('product_source.knowledge_base', $faqs);

        $stored = ProductSource::where('workspace_id', $this->wsA->id)->first()->fresh()->knowledge_base;
        $this->assertEquals($faqs, $stored);
    }

    public function test_admin_cannot_use_client_routes(): void
    {
        $admin = User::create([
            'name' => 'Admin', 'email' => 'admin@example.com',
            'password' => 'secret', 'role' => 'admin',
        ]);
        $token = $admin->createToken('dashboard')->plainTextToken;

        $this->auth($token)->getJson('/api/client/overview')->assertForbidden();
    }
}
