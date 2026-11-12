<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Page;
use App\Models\ProductSource;
use App\Models\Workspace;
use App\Services\ThunderBot\MessengerClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductImageCarouselTest extends TestCase
{
    use RefreshDatabase;

    public function test_carousel_includes_product_images(): void
    {
        Http::fake(['https://graph.facebook.com/*' => Http::response(['recipient_id' => '1', 'message_id' => 'm1'], 200)]);

        $workspace = Workspace::create(['name' => 'Img WS', 'slug' => 'img-ws-' . uniqid()]);
        $page = Page::create([
            'workspace_id' => $workspace->id,
            'page_id' => '1234567890123456',
            'name' => 'Img Page',
            'encrypted_token' => Crypt::encryptString('fake-token'),
            'webhook_subscribed' => true,
            'bot_enabled' => true,
        ]);

        $client = new MessengerClient($page);
        $client->sendProductCarousel('999', [
            ['id' => 'p1', 'name' => 'Demo Backpack', 'price' => 1499, 'currency' => '৳', 'image_url' => 'https://example.com/backpack.jpg'],
            ['id' => 'p2', 'name' => 'No Image Mug', 'price' => 349, 'currency' => '৳'],
        ]);

        Http::assertSent(function ($request) {
            $payload = $request->data()['message']['attachment']['payload'] ?? null;
            if (($payload['template_type'] ?? null) !== 'generic') {
                return false;
            }
            $elements = $payload['elements'] ?? [];

            return count($elements) === 2
                && ($elements[0]['image_url'] ?? null) === 'https://example.com/backpack.jpg'
                && !isset($elements[1]['image_url']);
        });
    }

    public function test_search_products_returns_image_url(): void
    {
        $workspace = Workspace::create(['name' => 'Img WS2', 'slug' => 'img-ws2-' . uniqid()]);
        Page::create([
            'workspace_id' => $workspace->id,
            'page_id' => '1234567890123457',
            'name' => 'Img Page 2',
            'encrypted_token' => Crypt::encryptString('fake-token'),
            'webhook_subscribed' => true,
            'bot_enabled' => true,
        ]);
        $source = ProductSource::create([
            'workspace_id' => $workspace->id,
            'type' => 'manual',
            'name' => 'Img Store',
            'config' => ['catalog' => [
                ['id' => 'p1', 'name' => 'Demo Backpack', 'price' => 1499, 'currency' => '৳', 'image_url' => 'https://example.com/backpack.jpg'],
            ]],
            'bot_persona' => 'Test.',
        ]);

        $adapter = new \App\Services\ThunderBot\ManualCatalogAdapter($source);
        $result = $adapter->searchProducts('backpack');

        $this->assertSame('https://example.com/backpack.jpg', $result['products'][0]['image_url']);
    }
}
