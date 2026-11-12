<?php

namespace Tests\Feature;

use App\Jobs\ProcessCommentEvent;
use App\Models\CommentDmLog;
use App\Models\Page;
use App\Models\ProductSource;
use App\Models\Workspace;
use App\Services\ThunderBot\AiProvider;
use App\Services\ThunderBot\AiResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Comment-to-DM post-specific context: the automation fetches the commented-on
 * Facebook post, matches it against the catalog, and AI-personalizes the DM.
 * Enrichment failures (post fetch / AI) must never break the DM send —
 * they fall back to the merchant's static template.
 */
class CommentPostContextTest extends TestCase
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

        $this->workspace = Workspace::create(['name' => 'PCC Store', 'slug' => 'pcc-'.uniqid()]);
        $this->page = Page::create([
            'workspace_id' => $this->workspace->id,
            'page_id' => '1116210354903332',
            'name' => 'PCC Page',
            'encrypted_token' => Crypt::encryptString('fake-page-token'),
            'webhook_subscribed' => true,
            'bot_enabled' => true,
        ]);

        ProductSource::create([
            'workspace_id' => $this->workspace->id,
            'type' => 'manual',
            'name' => 'PCC Catalog',
            'config' => ['catalog' => [
                ['id' => 'p1', 'name' => 'Demo Backpack', 'price' => 1499],
                ['id' => 'p2', 'name' => 'Demo Ceramic Mug', 'price' => 349],
            ]],
        ]);

        $this->workspace->updateSettings([
            'comment_dm_enabled' => true,
            'comment_dm_keywords' => 'price,pp,দাম',
            'comment_dm_message' => 'Details sent! Reply here.',
        ]);
    }

    /**
     * One Http::fake per test (first registration wins): the Graph post
     * fetch gets its own stub, the private_replies send another, and a
     * fallback covers everything else.
     */
    protected function fakeGraph(string $postMessage, int $postStatus = 200): void
    {
        Http::fake([
            'graph.facebook.com*/private_replies' => Http::response(['id' => 'mid.pr1'], 200),
            'graph.facebook.com*1116210354903332_999*' => Http::response(
                $postStatus === 200
                    ? ['id' => '1116210354903332_999', 'message' => $postMessage]
                    : ['error' => ['message' => 'bad post id', 'code' => 100]],
                $postStatus
            ),
            'graph.facebook.com*' => Http::response([], 200),
        ]);
    }

    protected function bindAi(string $dmText, ?\Throwable $throw = null): object
    {
        $fake = new class($dmText, $throw) implements AiProvider {
            public array $seen = [];

            public function __construct(
                private string $dmText,
                private ?\Throwable $throw,
            ) {}

            public function chat(array $messages, array $tools, array $options = []): AiResult
            {
                $this->seen = $messages;
                if ($this->throw !== null) {
                    throw $this->throw;
                }

                return new AiResult($this->dmText);
            }
        };
        app()->instance(AiProvider::class, $fake);

        return $fake;
    }

    protected function commentPayload(string $commentId, string $text, string $fromId = 'user-1'): array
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
                        'from' => ['id' => $fromId, 'name' => 'Rahim'],
                    ],
                ]],
            ]],
        ];
    }

    protected function sentDm(): ?string
    {
        $recorded = Http::recorded(fn ($request) => str_contains($request->url(), '/private_replies'));
        if ($recorded->isEmpty()) {
            return null;
        }

        return $recorded->first()[0]->data()['message'] ?? null;
    }

    public function test_keyword_comment_gets_ai_personalized_dm_with_product(): void
    {
        $this->fakeGraph('Demo Backpack - premium quality backpack, order now!');
        $fake = $this->bindAi('Demo Backpack er price ৳1499! Messenger e reply korun, order kore dicchi.');

        (new ProcessCommentEvent($this->commentPayload('pc1', 'pp?')))->handle();

        $log = CommentDmLog::where('comment_id', 'pc1')->firstOrFail();
        $this->assertTrue($log->message_sent);
        $this->assertTrue($log->ai_generated);
        $this->assertEquals('Demo Backpack', $log->product_name);
        $this->assertEquals('৳1499', $log->product_price);
        $this->assertStringContainsString('Demo Backpack', $log->post_excerpt);

        // The AI saw the post excerpt in its system prompt …
        $this->assertStringContainsString('Demo Backpack', $fake->seen[0]['content']);

        // … and the DM that actually went out names the product + price.
        $dm = $this->sentDm();
        $this->assertNotNull($dm);
        $this->assertStringContainsString('Demo Backpack', $dm);
        $this->assertStringContainsString('৳1499', $dm);
    }

    public function test_post_fetch_failure_falls_back_to_static_template(): void
    {
        $this->fakeGraph('', 400);
        $fake = $this->bindAi('AI DM that must not be used');

        (new ProcessCommentEvent($this->commentPayload('pc2', 'What is the price?')))->handle();

        $log = CommentDmLog::where('comment_id', 'pc2')->firstOrFail();
        $this->assertTrue($log->message_sent);
        $this->assertFalse($log->ai_generated);
        $this->assertNull($log->product_name);
        $this->assertNull($log->post_excerpt);

        // AI was never consulted; the static template went out instead.
        $this->assertSame([], $fake->seen);
        $this->assertSame('Details sent! Reply here.', $this->sentDm());
    }

    public function test_ai_failure_falls_back_to_static_template(): void
    {
        $this->fakeGraph('Demo Backpack - premium quality backpack, order now!');
        $this->bindAi('', new \RuntimeException('ai exploded'));

        (new ProcessCommentEvent($this->commentPayload('pc3', 'দাম কত?')))->handle();

        $log = CommentDmLog::where('comment_id', 'pc3')->firstOrFail();
        $this->assertTrue($log->message_sent);
        $this->assertFalse($log->ai_generated);

        // Product matching still ran (independent of AI) …
        $this->assertEquals('Demo Backpack', $log->product_name);
        $this->assertEquals('৳1499', $log->product_price);

        // … but the DM is the static template.
        $this->assertSame('Details sent! Reply here.', $this->sentDm());
    }
}
