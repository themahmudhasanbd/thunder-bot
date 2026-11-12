<?php

namespace Tests\Feature;

use App\Models\Page;
use App\Models\Plan;
use App\Models\ProductSource;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductAiImportTest extends TestCase
{
    use RefreshDatabase;

    protected Workspace $workspace;
    protected User $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);

        $this->workspace = Workspace::create(['name' => 'Import Store', 'slug' => 'import-'.uniqid()]);
        Page::create([
            'workspace_id' => $this->workspace->id,
            'page_id' => 'page-import-1',
            'name' => 'Import Page',
            'encrypted_token' => Crypt::encryptString('fake-page-token'),
            'bot_enabled' => true,
        ]);
        $this->client = User::create([
            'name' => 'Client', 'email' => 'client@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => $this->workspace->id,
        ]);

        config()->set('messenger.ai_key', 'test-key');
        config()->set('messenger.ai_base_url', 'https://openrouter.ai/api/v1');
    }

    protected function auth()
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->client->createToken('dashboard')->plainTextToken)
            ->withHeader('Accept', 'application/json');
    }

    private function sourceWithCatalog(array $catalog = []): ProductSource
    {
        return ProductSource::create([
            'workspace_id' => $this->workspace->id,
            'name' => 'Catalog', 'type' => 'manual',
            'config' => ['catalog' => $catalog],
        ]);
    }

    private function csvFile(string $content, string $name = 'products.csv'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'imp').'.csv';
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, 'text/csv', null, true);
    }

    private function fakeAi(array $products): void
    {
        Http::fake([
            'openrouter.ai/*' => Http::response([
                'choices' => [['message' => ['content' => json_encode($products)]]],
            ], 200),
        ]);
    }

    // ---------------------------------------------------------- preview

    public function test_csv_direct_parse_preview_then_confirm(): void
    {
        $this->sourceWithCatalog();

        $file = $this->csvFile("name,price,category\nBackpack,1499,Bags\nMug,349,Home\n");
        $preview = $this->auth()->post('/api/client/product-source/ai-import', ['file' => $file]);

        $preview->assertOk()
            ->assertJsonPath('parse_mode', 'direct')
            ->assertJsonCount(2, 'rows')
            ->assertJsonPath('usage.limit', 20); // Free plan fallback: 20 products

        $token = $preview->json('token');
        $this->assertNotEmpty($token);

        $confirm = $this->auth()->postJson('/api/client/product-source/ai-import/confirm', [
            'token' => $token, 'indexes' => [0, 1],
        ]);
        $confirm->assertOk()->assertJson(['created' => 2, 'skipped' => 0]);

        $catalog = ProductSource::first()->config['catalog'];
        $this->assertCount(2, $catalog);
        $this->assertSame('Backpack', $catalog[0]['name']);
        $this->assertSame('Mug', $catalog[1]['name']);
    }

    public function test_messy_txt_goes_through_ai(): void
    {
        $this->sourceWithCatalog();
        $this->fakeAi([
            ['name' => 'Demo Backpack', 'price' => 1499, 'category' => 'Bags'],
            ['name' => 'Bad Row'], // missing price → validation error
        ]);

        $path = tempnam(sys_get_temp_dir(), 'imp').'.txt';
        file_put_contents($path, "New arrival! Demo Backpack dam 1499 taka, khub bhalo bag.\nAlso something without a price.");
        $file = new UploadedFile($path, 'notes.txt', 'text/plain', null, true);

        $preview = $this->auth()->post('/api/client/product-source/ai-import', ['file' => $file]);

        $preview->assertOk()->assertJsonPath('parse_mode', 'ai');
        $this->assertCount(1, $preview->json('rows'));
        $this->assertSame('Demo Backpack', $preview->json('rows.0.name'));
        $this->assertCount(1, $preview->json('errors'));
    }

    public function test_plan_limit_blocks_confirm(): void
    {
        $this->sourceWithCatalog([['id' => 'p1', 'name' => 'Existing', 'price' => 10]]);

        $plan = Plan::create([
            'name' => 'Tiny', 'slug' => 'tiny-'.uniqid(), 'price_monthly' => 0,
            'limits' => ['max_products' => 1],
        ]);
        Subscription::create([
            'workspace_id' => $this->workspace->id, 'plan_id' => $plan->id,
            'status' => 'active', 'starts_at' => now(), 'ends_at' => now()->addMonth(),
        ]);

        $file = $this->csvFile("name,price\nA,100\nB,200\n");
        $token = $this->auth()->post('/api/client/product-source/ai-import', ['file' => $file])
            ->assertOk()->json('token');

        $confirm = $this->auth()->postJson('/api/client/product-source/ai-import/confirm', [
            'token' => $token, 'indexes' => [0, 1],
        ]);
        $confirm->assertStatus(422)->assertJsonPath('code', 'plan_limit_exceeded');
        $this->assertSame(0, $confirm->json('fits'));

        // Nothing was created.
        $this->assertCount(1, ProductSource::first()->config['catalog']);
    }

    public function test_garbage_file_returns_422(): void
    {
        $this->sourceWithCatalog();
        Http::fake([
            'openrouter.ai/*' => Http::response([
                'choices' => [['message' => ['content' => 'not json at all {{{']]],
            ], 200),
        ]);

        // Plain text with no delimiter and no product data → AI path → bad JSON → 422.
        $path = tempnam(sys_get_temp_dir(), 'imp').'.txt';
        file_put_contents($path, "hello world this is just a note\nsecond line with no structure");
        $file = new UploadedFile($path, 'notes.txt', 'text/plain', null, true);

        $this->auth()->post('/api/client/product-source/ai-import', ['file' => $file])
            ->assertStatus(422);
    }

    public function test_unsupported_extension_rejected(): void
    {
        $this->sourceWithCatalog();

        $path = tempnam(sys_get_temp_dir(), 'imp').'.pdf';
        file_put_contents($path, '%PDF-1.4 fake');
        $file = new UploadedFile($path, 'doc.pdf', 'application/pdf', null, true);

        $this->auth()->post('/api/client/product-source/ai-import', ['file' => $file])
            ->assertStatus(422);
    }

    public function test_expired_preview_returns_410(): void
    {
        $this->sourceWithCatalog();

        $file = $this->csvFile("name,price\nA,100\n");
        $token = $this->auth()->post('/api/client/product-source/ai-import', ['file' => $file])
            ->assertOk()->json('token');

        Cache::forget('product_import_preview:'.$token);

        $this->auth()->postJson('/api/client/product-source/ai-import/confirm', [
            'token' => $token, 'indexes' => [0],
        ])->assertStatus(410);
    }

    public function test_confirm_subset_skips_rest(): void
    {
        $this->sourceWithCatalog();

        $file = $this->csvFile("name,price\nA,100\nB,200\nC,300\n");
        $token = $this->auth()->post('/api/client/product-source/ai-import', ['file' => $file])
            ->assertOk()->json('token');

        $confirm = $this->auth()->postJson('/api/client/product-source/ai-import/confirm', [
            'token' => $token, 'indexes' => [0, 2],
        ]);
        $confirm->assertOk()->assertJson(['created' => 2, 'skipped' => 1]);

        $names = collect(ProductSource::first()->config['catalog'])->pluck('name')->all();
        $this->assertEquals(['A', 'C'], $names);
    }

    public function test_import_history_lists_runs(): void
    {
        $this->sourceWithCatalog();

        $file = $this->csvFile("name,price\nA,100\n");
        $token = $this->auth()->post('/api/client/product-source/ai-import', ['file' => $file])
            ->assertOk()->json('token');
        $this->auth()->postJson('/api/client/product-source/ai-import/confirm', [
            'token' => $token, 'indexes' => [0],
        ])->assertOk();

        $history = $this->auth()->get('/api/client/product-source/imports')->assertOk();
        $this->assertCount(1, $history->json('imports'));
        $this->assertSame('products.csv', $history->json('imports.0.file_name'));
        $this->assertSame('confirmed', $history->json('imports.0.status'));
        $this->assertSame(1, $history->json('imports.0.rows_created'));
    }
}
