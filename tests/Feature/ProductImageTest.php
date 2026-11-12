<?php

namespace Tests\Feature;

use App\Jobs\MatchProductImage;
use App\Jobs\ProcessMessengerEvent;
use App\Models\CartSession;
use App\Models\Conversation;
use App\Models\Page;
use App\Models\ProductImageMatch;
use App\Models\ProductSource;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductImageTest extends TestCase
{
    use RefreshDatabase;

    protected Workspace $workspace;
    protected Page $page;
    protected Conversation $conversation;
    protected string $tinyPng;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('messenger.ai_key', 'test-key');
        Config::set('messenger.ai_base_url', 'https://openrouter.ai/api/v1');
        Config::set('messenger.ai_vision_model', 'auto/best-vision');
        Config::set('messenger.graph_version', 'v25.0');

        Storage::fake('public');

        $this->workspace = Workspace::create(['name' => 'Photo Store', 'slug' => 'photo-'.uniqid()]);
        $this->page = Page::create([
            'workspace_id' => $this->workspace->id,
            'page_id' => 'p-'.uniqid(),
            'name' => 'Test Page',
            'encrypted_token' => Crypt::encryptString('fake-page-token'),
            'bot_enabled' => true,
        ]);

        ProductSource::create([
            'workspace_id' => $this->workspace->id,
            'type' => 'manual',
            'name' => 'Catalog',
            'config' => ['catalog' => [
                ['id' => 'w1', 'name' => 'Leather Wallet', 'price' => 899, 'category' => 'Accessories'],
                ['id' => 'b1', 'name' => 'Denim Jacket', 'price' => 2499, 'category' => 'Clothing'],
            ]],
        ]);

        $this->conversation = Conversation::create([
            'page_id' => $this->page->id,
            'psid' => 'psid-'.uniqid(),
            'status' => 'bot',
            'last_customer_message_at' => now(),
        ]);

        // 1x1 red PNG.
        $this->tinyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    }

    protected function fakeAll($visionStub): void
    {
        Http::fake([
            'openrouter.ai*' => $visionStub,
            'graph.facebook.com*' => Http::response(['recipient_id' => 'x', 'message_id' => 'mid.1'], 200),
            '*fbcdn*' => Http::response($this->tinyPng, 200, ['Content-Type' => 'image/png']),
        ]);
    }

    protected function visionOk(string $content)
    {
        return Http::response(['choices' => [['message' => ['content' => $content]]]], 200);
    }

    protected function imagePayload(string $mid = 'm-img-1'): array
    {
        return [
            'object' => 'page',
            'entry' => [[
                'id' => $this->page->page_id,
                'messaging' => [[
                    'sender' => ['id' => $this->conversation->psid],
                    'message' => [
                        'mid' => $mid,
                        'attachments' => [[
                            'type' => 'image',
                            'payload' => ['url' => 'https://scontent.fbcdn.net/v/photo.jpg'],
                        ]],
                    ],
                ]],
            ]],
        ];
    }

    protected function makeMatch(): ProductImageMatch
    {
        $path = 'chat-images/'.$this->workspace->id.'/test.png';
        Storage::disk('public')->put($path, $this->tinyPng);

        return ProductImageMatch::create([
            'workspace_id' => $this->workspace->id,
            'conversation_id' => $this->conversation->id,
            'image_path' => $path,
            'image_url' => 'http://localhost/storage/'.$path,
            'status' => 'pending',
        ]);
    }

    public function test_image_message_creates_match_and_dispatches_job(): void
    {
        Queue::fake();
        $this->fakeAll($this->visionOk('{}'));

        // NOTE: dispatchSync() + Queue::fake() only records the job, so
        // invoke the handler directly to exercise the image branch.
        (new ProcessMessengerEvent($this->imagePayload()))
            ->handle(app(\App\Services\ThunderBot\ThunderBotBrain::class));

        $match = ProductImageMatch::where('conversation_id', $this->conversation->id)->first();
        $this->assertNotNull($match);
        $this->assertEquals('pending', $match->status);
        $this->assertTrue(Storage::disk('public')->exists($match->image_path));
        Queue::assertPushed(MatchProductImage::class);

        $inbound = $this->conversation->messages()->where('direction', 'in')->first();
        $this->assertNotNull($inbound->payload['image_url'] ?? null);
    }

    public function test_match_flow_sends_product_reply_and_tracks_cart(): void
    {
        $this->fakeAll($this->visionOk('{"description": "leather wallet", "attributes": ["brown", "leather"]}'));
        $match = $this->makeMatch();

        MatchProductImage::dispatchSync($match->id);

        $match->refresh();
        $this->assertEquals('matched', $match->status);
        $this->assertEquals('w1', $match->matched_product['id']);
        $this->assertEquals('leather wallet', $match->vision_description);

        $outbound = $this->conversation->messages()->where('direction', 'out')->latest()->first();
        $this->assertNotNull($outbound);
        $this->assertStringContainsString('Leather Wallet', $outbound->body);
        $this->assertStringContainsString('899', $outbound->body);

        // Matched product feeds abandoned-cart tracking.
        $session = CartSession::where('conversation_id', $this->conversation->id)->first();
        $this->assertNotNull($session);
        $this->assertEquals('w1', $session->items[0]['id']);
    }

    public function test_multiple_candidates_disambiguate_picks_best(): void
    {
        // Description matches both products; vision picks b1.
        $calls = 0;
        $this->fakeAll(function () use (&$calls) {
            $calls++;
            $content = $calls === 1
                ? '{"description": "jacket", "attributes": []}'
                : '{"product_id": "b1", "confidence": 0.9}';

            return Http::response(['choices' => [['message' => ['content' => $content]]]], 200);
        });
        $match = $this->makeMatch();

        // Add a second jacket so the description matches 2 candidates.
        $source = ProductSource::where('workspace_id', $this->workspace->id)->first();
        $config = $source->config;
        $config['catalog'][] = ['id' => 'b2', 'name' => 'Winter Jacket', 'price' => 3299, 'category' => 'Clothing'];
        $source->update(['config' => $config]);

        MatchProductImage::dispatchSync($match->id);

        $match->refresh();
        $this->assertEquals('matched', $match->status);
        $this->assertEquals('b1', $match->matched_product['id']);
        $this->assertEquals(0.9, $match->confidence);
    }

    public function test_no_match_sends_fallback(): void
    {
        $this->fakeAll($this->visionOk('{"description": "flying car", "attributes": []}'));
        $match = $this->makeMatch();

        MatchProductImage::dispatchSync($match->id);

        $match->refresh();
        $this->assertEquals('no_match', $match->status);

        $outbound = $this->conversation->messages()->where('direction', 'out')->latest()->first();
        $this->assertNotNull($outbound);
        $this->assertStringContainsString('খুঁজে পাইনি', $outbound->body);
    }

    public function test_vision_failure_marks_failed_and_replies_gracefully(): void
    {
        $this->fakeAll(Http::response(['error' => 'boom'], 500));
        $match = $this->makeMatch();

        MatchProductImage::dispatchSync($match->id);

        $match->refresh();
        $this->assertEquals('failed', $match->status);
        $this->assertStringContainsString('HTTP 500', $match->error);

        $outbound = $this->conversation->messages()->where('direction', 'out')->latest()->first();
        $this->assertNotNull($outbound);
    }

    public function test_opted_out_conversation_suppresses_match(): void
    {
        $this->fakeAll($this->visionOk('{"description": "leather wallet", "attributes": []}'));
        $this->conversation->update(['opted_out' => true]);
        $match = $this->makeMatch();

        MatchProductImage::dispatchSync($match->id);

        $match->refresh();
        $this->assertEquals('failed', $match->status);
        $this->assertStringContainsString('suppressed', $match->error);
        $this->assertEquals(0, $this->conversation->messages()->where('direction', 'out')->count());
    }

    public function test_other_workspace_cannot_touch_matches(): void
    {
        $other = Workspace::create(['name' => 'Other', 'slug' => 'other-'.uniqid()]);
        $match = $this->makeMatch();
        $match->update(['workspace_id' => $other->id]);

        $this->assertEquals(0, ProductImageMatch::where('workspace_id', $this->workspace->id)->count());
        $this->assertEquals(1, ProductImageMatch::where('workspace_id', $other->id)->count());
    }
}
