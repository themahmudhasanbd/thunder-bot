<?php

namespace Tests\Feature;

use App\Models\CommentDmLog;
use App\Models\Page;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

/**
 * Comment-to-DM activity log API: workspace-scoped, read-only,
 * filterable by sent/skipped status and skip reason.
 */
class CommentDmLogApiTest extends TestCase
{
    use RefreshDatabase;

    protected Workspace $workspace;
    protected Page $page;
    protected string $clientToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = Workspace::create(['name' => 'CDL Store', 'slug' => 'cdl-'.uniqid()]);
        $this->page = Page::create([
            'workspace_id' => $this->workspace->id,
            'page_id' => '1116210354903332',
            'name' => 'CDL Page',
            'encrypted_token' => Crypt::encryptString('fake-page-token'),
            'webhook_subscribed' => true,
            'bot_enabled' => true,
        ]);

        $client = User::create([
            'name' => 'Client', 'email' => 'client@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => $this->workspace->id,
        ]);
        $this->clientToken = $client->createToken('t', expiresAt: now()->addDay())->plainTextToken;
    }

    protected function auth()
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->clientToken);
    }

    protected function makeLog(array $overrides = []): CommentDmLog
    {
        return CommentDmLog::create(array_merge([
            'workspace_id' => $this->workspace->id,
            'page_id' => $this->page->id, // UUID FK -> pages.id
            'comment_id' => 'c_'.uniqid(),
            'commenter_id' => 'user-1',
            'commenter_name' => 'Rahim',
            'post_id' => '1116210354903332_999',
            'matched_keyword' => 'pp',
            'message_sent' => true,
            'skip_reason' => null,
        ], $overrides));
    }

    public function test_returns_200_with_own_workspace_logs(): void
    {
        $this->makeLog(['commenter_name' => 'Rahim']);
        $this->makeLog(['commenter_name' => 'Karim', 'matched_keyword' => 'দাম']);

        $res = $this->auth()->getJson('/api/client/automations/comment-dms');

        $res->assertOk();
        $res->assertJsonPath('meta.total', 2);
        $names = collect($res->json('data'))->pluck('commenter_name')->all();
        $this->assertContains('Rahim', $names);
        $this->assertContains('Karim', $names);
        $res->assertJsonStructure([
            'data' => [['id', 'commenter_name', 'post_id', 'matched_keyword', 'message_sent', 'skip_reason', 'created_at']],
            'meta' => ['current_page', 'last_page', 'total'],
        ]);
    }

    public function test_empty_for_workspace_with_no_logs(): void
    {
        $res = $this->auth()->getJson('/api/client/automations/comment-dms');

        $res->assertOk();
        $res->assertJsonPath('meta.total', 0);
        $res->assertJsonPath('data', []);
    }

    public function test_unauthenticated_returns_401(): void
    {
        $this->getJson('/api/client/automations/comment-dms')->assertUnauthorized();
    }

    public function test_client_without_workspace_gets_403(): void
    {
        $lonely = User::create([
            'name' => 'Lonely', 'email' => 'lonely@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => null,
        ]);
        $token = $lonely->createToken('t', expiresAt: now()->addDay())->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/client/automations/comment-dms')
            ->assertForbidden();
    }

    public function test_status_filter_skipped(): void
    {
        $this->makeLog(['message_sent' => true]);
        $this->makeLog(['message_sent' => false, 'skip_reason' => 'rate_limited', 'matched_keyword' => null]);
        $this->makeLog(['message_sent' => false, 'skip_reason' => 'no_keyword', 'matched_keyword' => null]);

        $res = $this->auth()->getJson('/api/client/automations/comment-dms?status=skipped');

        $res->assertOk();
        $res->assertJsonPath('meta.total', 2);
        $this->assertTrue(collect($res->json('data'))->every(fn ($r) => $r['message_sent'] === false));

        $reasoned = $this->auth()->getJson('/api/client/automations/comment-dms?status=skipped&reason=rate_limited');
        $reasoned->assertOk();
        $reasoned->assertJsonPath('meta.total', 1);
        $reasoned->assertJsonPath('data.0.skip_reason', 'rate_limited');
    }

    public function test_cannot_see_another_workspace_logs(): void
    {
        $other = Workspace::create(['name' => 'Other Store', 'slug' => 'other-'.uniqid()]);
        $otherPage = Page::create([
            'workspace_id' => $other->id,
            'page_id' => '999888777',
            'name' => 'Other Page',
            'encrypted_token' => Crypt::encryptString('fake-page-token'),
            'webhook_subscribed' => true,
            'bot_enabled' => true,
        ]);
        CommentDmLog::create([
            'workspace_id' => $other->id,
            'page_id' => $otherPage->id, // UUID FK -> pages.id
            'comment_id' => 'c_other',
            'commenter_id' => 'user-9',
            'commenter_name' => 'Stranger',
            'post_id' => '999_1',
            'matched_keyword' => 'price',
            'message_sent' => true,
        ]);
        $mine = $this->makeLog(['commenter_name' => 'Rahim']);

        $res = $this->auth()->getJson('/api/client/automations/comment-dms');

        $res->assertOk();
        $res->assertJsonPath('meta.total', 1);
        $res->assertJsonPath('data.0.id', $mine->id);
    }
}
