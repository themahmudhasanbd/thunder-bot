<?php

namespace Tests\Feature;

use App\Jobs\ProcessCommentEvent;
use App\Models\CommentDmLog;
use App\Models\Page;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Comment-to-DM automation: keyword-triggered private replies to Page
 * post comments, with policy guardrails (opt-in, keyword match,
 * 24h per-user rate limit, idempotency).
 */
class CommentDmTest extends TestCase
{
    use RefreshDatabase;

    protected Workspace $workspace;
    protected Page $page;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('messenger.ai_key', 'test-key');
        Config::set('messenger.ai_base_url', 'https://openrouter.ai/api/v1');
        Config::set('messenger.graph_version', 'v25.0');

        $this->workspace = Workspace::create(['name' => 'CM Store', 'slug' => 'cm-'.uniqid()]);
        $this->page = Page::create([
            'workspace_id' => $this->workspace->id,
            'page_id' => '1116210354903332',
            'name' => 'CM Page',
            'encrypted_token' => Crypt::encryptString('fake-page-token'),
            'webhook_subscribed' => true,
            'bot_enabled' => true,
        ]);

        Http::fake([
            'graph.facebook.com*/private_replies' => Http::response(['id' => 'mid.pr1'], 200),
            'graph.facebook.com*' => Http::response([], 200),
        ]);
    }

    protected function enable(array $overrides = []): void
    {
        $this->workspace->updateSettings(array_merge([
            'comment_dm_enabled' => true,
            'comment_dm_keywords' => 'price,pp,দাম',
            'comment_dm_message' => 'Details sent! Reply here.',
        ], $overrides));
    }

    protected function commentPayload(string $commentId, string $text, string $fromId = 'user-1', string $fromName = 'Rahim'): array
    {
        return [
            'entry' => [[
                'id' => '1116210354903332',
                'changes' => [[
                    'field' => 'feed',
                    'value' => [
                        'item' => 'comment',
                        'verb' => 'add',
                        'comment_id' => $commentId,
                        'post_id' => '1116210354903332_999',
                        'message' => $text,
                        'from' => ['id' => $fromId, 'name' => $fromName],
                    ],
                ]],
            ]],
        ];
    }

    protected function dispatch(array $payload): void
    {
        (new ProcessCommentEvent($payload))->handle();
    }

    public function test_keyword_match_sends_private_reply(): void
    {
        $this->enable();

        $this->dispatch($this->commentPayload('c1', 'What is the price?'));

        $log = CommentDmLog::where('comment_id', 'c1')->firstOrFail();
        $this->assertTrue($log->message_sent);
        $this->assertEquals('price', $log->matched_keyword);
        $this->assertNull($log->skip_reason);

        Http::assertSent(fn ($request) =>
            str_contains($request->url(), '/c1/private_replies')
            && ($request->data()['message'] ?? '') === 'Details sent! Reply here.'
        );
    }

    public function test_bangla_keyword_matches(): void
    {
        $this->enable();

        $this->dispatch($this->commentPayload('c2', 'এইটার দাম কত?'));

        $log = CommentDmLog::where('comment_id', 'c2')->firstOrFail();
        $this->assertTrue($log->message_sent);
        $this->assertEquals('দাম', $log->matched_keyword);
    }

    public function test_no_keyword_match_sends_nothing(): void
    {
        $this->enable();

        $this->dispatch($this->commentPayload('c3', 'Nice product!'));

        $log = CommentDmLog::where('comment_id', 'c3')->firstOrFail();
        $this->assertFalse($log->message_sent);
        $this->assertEquals('no_keyword', $log->skip_reason);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'private_replies'));
    }

    public function test_disabled_by_default_sends_nothing(): void
    {
        // comment_dm_enabled defaults to false — no enable() call.
        $this->dispatch($this->commentPayload('c4', 'price please'));

        $log = CommentDmLog::where('comment_id', 'c4')->firstOrFail();
        $this->assertFalse($log->message_sent);
        $this->assertEquals('disabled', $log->skip_reason);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'private_replies'));
    }

    public function test_page_own_comment_is_ignored(): void
    {
        $this->enable();

        $payload = $this->commentPayload('c5', 'price is 500', '1116210354903332', 'CM Page');
        $this->dispatch($payload);

        $this->assertNull(CommentDmLog::where('comment_id', 'c5')->first());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'private_replies'));
    }

    public function test_duplicate_comment_is_idempotent(): void
    {
        $this->enable();

        $payload = $this->commentPayload('c6', 'pp?');
        $this->dispatch($payload);
        $this->dispatch($payload);

        $this->assertEquals(1, CommentDmLog::where('comment_id', 'c6')->count());
    }

    public function test_one_dm_per_commenter_per_24h(): void
    {
        $this->enable();

        $this->dispatch($this->commentPayload('c7', 'price?', 'user-9'));
        $this->dispatch($this->commentPayload('c8', 'price again?', 'user-9'));

        $this->assertTrue(CommentDmLog::where('comment_id', 'c7')->first()->message_sent);
        $second = CommentDmLog::where('comment_id', 'c8')->firstOrFail();
        $this->assertFalse($second->message_sent);
        $this->assertEquals('rate_limited', $second->skip_reason);
    }

    public function test_different_commenter_still_gets_dm(): void
    {
        $this->enable();

        $this->dispatch($this->commentPayload('c9', 'price?', 'user-10'));
        $this->dispatch($this->commentPayload('c10', 'price?', 'user-11'));

        $this->assertTrue(CommentDmLog::where('comment_id', 'c9')->first()->message_sent);
        $this->assertTrue(CommentDmLog::where('comment_id', 'c10')->first()->message_sent);
    }
}
