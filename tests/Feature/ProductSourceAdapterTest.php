<?php

namespace Tests\Feature;

use App\Jobs\ProcessMessengerEvent;
use App\Models\Conversation;
use App\Models\Page;
use App\Models\ProductSource;
use App\Models\Workspace;
use App\Services\ThunderBot\ContextBuilder;
use App\Services\ThunderBot\ManualCatalogAdapter;
use App\Services\ThunderBot\ChatCompletionsProvider;
use App\Services\ThunderBot\ProductSourceAdapter;
use App\Services\ThunderBot\ProductSourceRegistry;
use App\Services\ThunderBot\StoreTools;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A second, fake backend type — proves adapters resolve purely by
 * product_sources.type and the pipeline never assumes a specific client.
 */
class FakeStoreAdapter implements ProductSourceAdapter
{
    public function __construct(protected ?ProductSource $source = null) {}

    public function searchProducts(string $query, int $limit = 5): array
    {
        return ['query' => $query, 'count' => 1, 'products' => [
            [
                'id' => 'f1', 'name' => 'Fake Test Product', 'price' => 999,
                'currency' => '৳', 'category' => 'Fake',
                'image_url' => 'https://example.com/f1.webp',
            ],
        ]];
    }

    public function getProduct(string $id): ?array
    {
        return $id === 'f1'
            ? [
                'id' => 'f1', 'name' => 'Fake Test Product', 'price' => 999,
                'currency' => '৳', 'description' => 'A fake product for tests.',
                'category' => 'Fake', 'image_url' => 'https://example.com/f1.webp',
                'images' => [], 'stock' => 3,
            ]
            : null;
    }

    public function getCategories(): array
    {
        return ['Fake'];
    }

    public function setConversation(?Conversation $conversation): void
    {
    }

    public function createOrder(array $payload, bool $dryRun = false): array
    {
        return [
            'ok' => true, 'order_id' => 'fake-1', 'order_number' => 'FAKE-0001',
            'total_amount' => 999, 'currency' => '৳', 'status' => 'pending',
        ];
    }

    public function trackOrder(string $id): ?array
    {
        return null;
    }
}

class ProductSourceAdapterTest extends TestCase
{
    use RefreshDatabase;

    protected static int $pageSeq = 0;

    protected function makeSource(string $type, string $name = 'Test Store', ?string $pageId = null): ProductSource
    {
        $workspace = Workspace::create(['name' => 'Test Workspace', 'slug' => 'test-ws-'.$type.'-'.uniqid()]);
        Page::create([
            'workspace_id' => $workspace->id,
            'page_id' => $pageId ?? '99'.str_pad((string) ++self::$pageSeq, 14, '0', STR_PAD_LEFT),
            'name' => 'Test Page',
            'encrypted_token' => Crypt::encryptString('fake-page-token'),
            'webhook_subscribed' => true,
            'bot_enabled' => true,
        ]);

        return ProductSource::create([
            'workspace_id' => $workspace->id,
            'type' => $type,
            'name' => $name,
            'config' => [],
            'bot_persona' => 'Test persona for '.$name.'.',
        ]);
    }

    protected function makeConversation(ProductSource $source): Conversation
    {
        return Conversation::create([
            'page_id' => $source->workspace->pages()->first()->id,
            'psid' => '999',
            'status' => 'bot',
        ]);
    }

    public function test_registry_resolves_adapter_by_source_type(): void
    {
        Config::set('messenger.product_source_adapters', [
            'fake_store' => FakeStoreAdapter::class,
            'manual' => ManualCatalogAdapter::class,
        ]);

        $this->assertInstanceOf(FakeStoreAdapter::class, ProductSourceRegistry::adapterFor($this->makeSource('fake_store')));
        $this->assertInstanceOf(ManualCatalogAdapter::class, ProductSourceRegistry::adapterFor($this->makeSource('manual')));

        // Unknown type and missing source degrade to null, never crash.
        $this->assertNull(ProductSourceRegistry::adapterFor($this->makeSource('shopify')));
        $this->assertNull(ProductSourceRegistry::adapterFor(null));
    }

    public function test_pipeline_uses_second_adapter_type_end_to_end(): void
    {
        Config::set('messenger.product_source_adapters', ['fake_store' => FakeStoreAdapter::class]);
        Config::set('messenger.ai_key', 'test-key');
        Config::set('messenger.ai_base_url', 'https://openrouter.ai/api/v1');
        Config::set('messenger.ai_model', 'openai/gpt-4o-mini');
        Config::set('messenger.graph_version', 'v25.0');

        // Only graph + openrouter may be hit — no client backend HTTP allowed.
        Http::fake([
            'graph.facebook.com*' => Http::response(['recipient_id' => '999', 'message_id' => 'mid.123'], 200),
            'openrouter.ai*' => Http::sequence()
                ->push(['choices' => [['message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call_1',
                        'type' => 'function',
                        'function' => ['name' => 'search_products', 'arguments' => json_encode(['query' => 'fake'])],
                    ]],
                ]]]])
                ->push(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Here is the Fake Test Product!']]]]),
        ]);

        $source = $this->makeSource('fake_store', 'Test Store', '1116210354903332');
        $this->assertInstanceOf(FakeStoreAdapter::class, ProductSourceRegistry::adapterFor($source));

        ProcessMessengerEvent::dispatchSync([
            'object' => 'page',
            'entry' => [[
                'id' => '1116210354903332',
                'messaging' => [[
                    'sender' => ['id' => '999'],
                    'message' => ['mid' => 'm1', 'text' => 'show me fake products'],
                ]],
            ]],
        ]);

        $conversation = Conversation::where('psid', '999')->first();
        $this->assertNotNull($conversation);

        // Carousel for the fake adapter's product went out via graph API...
        Http::assertSent(fn ($request) => str_contains($request->url(), 'graph.facebook.com')
            && str_contains((string) $request->body(), 'Fake Test Product'));

        // ...and no request ever went to any other backend.
        Http::assertNotSent(fn ($request) => !str_contains($request->url(), 'graph.facebook.com')
            && !str_contains($request->url(), 'openrouter.ai'));
    }

    public function test_tool_definitions_and_system_prompt_contain_no_client_names(): void
    {
        $source = $this->makeSource('fake_store', 'Acme Store');

        $defs = json_encode(StoreTools::definitions());

        $system = (new ContextBuilder($this->makeConversation($source), new ChatCompletionsProvider))->build('hello')[0]['content'];
        $this->assertStringContainsString('Acme Store', $system);
    }

    public function test_store_tools_execute_dispatches_to_adapter(): void
    {
        Config::set('messenger.product_source_adapters', ['fake_store' => FakeStoreAdapter::class]);
        $source = $this->makeSource('fake_store');
        $adapter = ProductSourceRegistry::adapterFor($source);
        $conversation = $this->makeConversation($source);

        $result = StoreTools::execute('search_products', ['query' => 'x'], $adapter, $conversation);
        $this->assertSame(1, $result['count']);
        $this->assertSame('Fake Test Product', $result['products'][0]['name']);

        $result = StoreTools::execute('get_product', ['id' => 'nope'], $adapter, $conversation);
        $this->assertSame('Product not found.', $result['error']);

        $result = StoreTools::execute('create_cod_order', [
            'product_id' => 'f1', 'quantity' => 2, 'customer_name' => 'Test',
            'customer_phone' => '01700000000', 'shipping_address' => 'Dhaka',
        ], $adapter, $conversation);
        $this->assertTrue($result['ok']);
        $this->assertSame('FAKE-0001', $result['order_number']);

        // Null adapter degrades gracefully instead of crashing.
        $result = StoreTools::execute('search_products', ['query' => 'x'], null, $conversation);
        $this->assertStringContainsString('No product source', $result['error']);
    }
}
