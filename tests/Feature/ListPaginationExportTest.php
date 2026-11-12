<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Order;
use App\Models\Page;
use App\Models\ProductSource;
use App\Models\UnansweredQuestion;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * List/search/pagination/exports: order search + CSV export (client &
 * admin), conversation search/status, handoff + unanswered bulk resolve,
 * unanswered → FAQ promotion, product CSV import/export/bulk-delete,
 * page webhook repair, per_page on index endpoints.
 */
class ListPaginationExportTest extends TestCase
{
    use RefreshDatabase;

    protected Workspace $workspace;
    protected Page $page;
    protected User $client;
    protected ?User $admin = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = Workspace::create(['name' => 'List Store', 'slug' => 'list-'.uniqid()]);
        $this->page = Page::create([
            'workspace_id' => $this->workspace->id,
            'page_id' => 'page-list-1',
            'name' => 'List Page',
            'encrypted_token' => Crypt::encryptString('fake-page-token'),
            'bot_enabled' => true,
        ]);
        $this->client = User::create([
            'name' => 'Client', 'email' => 'client@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => $this->workspace->id,
        ]);
    }

    protected function auth()
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->client->createToken('dashboard')->plainTextToken);
    }

    protected function adminAuth()
    {
        if (!$this->admin) {
            $this->admin = User::create([
                'name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'secret123',
                'role' => 'admin',
            ]);
        }

        // Drop any guard-cached user: Laravel reuses the app across calls in
        // one test, so a previously-authenticated client would otherwise keep
        // being returned for these admin requests (→ 403).
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$this->admin->createToken('dashboard')->plainTextToken);
    }

    protected function makeOrder(string $number, string $name, string $phone): Order
    {
        return Order::create([
            'workspace_id' => $this->workspace->id,
            'order_number' => $number,
            'customer_name' => $name,
            'customer_phone' => $phone,
            'items' => [['name' => 'Widget', 'qty' => 1]],
            'total' => 500,
            'status' => 'pending',
        ]);
    }

    // -------------------------------------------------- orders search

    public function test_client_orders_search_matches_number_name_phone(): void
    {
        $this->makeOrder('TB-9001', 'Karim Uddin', '01711111111');
        $this->makeOrder('TB-9002', 'Rahim Ali', '01822222222');

        $auth = $this->auth();

        $res = $auth->getJson('/api/client/orders?search=karim')->assertOk();
        $this->assertCount(1, $res->json('data'));
        $this->assertSame('TB-9001', $res->json('data.0.order_number'));

        $res = $auth->getJson('/api/client/orders?search=01822222222')->assertOk();
        $this->assertCount(1, $res->json('data'));

        $res = $auth->getJson('/api/client/orders?search=TB-900')->assertOk();
        $this->assertCount(2, $res->json('data'));

        $res = $auth->getJson('/api/client/orders?search=zzz-no-match')->assertOk();
        $this->assertCount(0, $res->json('data'));
    }

    public function test_client_orders_per_page(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->makeOrder('TB-91'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'Name '.$i, '0170000000'.$i);
        }

        $res = $this->auth()->getJson('/api/client/orders?per_page=2')->assertOk();
        $this->assertCount(2, $res->json('data'));
        $this->assertSame(2, $res->json('meta.per_page'));
        $this->assertSame(5, $res->json('meta.total'));
        $this->assertSame(3, $res->json('meta.last_page'));

        // per_page is capped at 100.
        $res = $this->auth()->getJson('/api/client/orders?per_page=500')->assertOk();
        $this->assertSame(100, $res->json('meta.per_page'));
    }

    public function test_admin_orders_search_and_export(): void
    {
        $this->makeOrder('TB-9201', 'Karim Uddin', '01711111111');

        $this->adminAuth()->getJson('/api/admin/orders?search=karim')
            ->assertOk()
            ->assertJsonPath('data.0.order_number', 'TB-9201');

        $response = $this->adminAuth()->get('/api/admin/orders/export?search=karim');
        $response->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('TB-9201', $response->streamedContent());
        $this->assertStringContainsString('Karim Uddin', $response->streamedContent());
    }

    public function test_client_orders_export_csv(): void
    {
        $this->makeOrder('TB-9301', 'Export Guy', '01933333333');

        $response = $this->auth()->get('/api/client/orders/export');
        $response->assertOk();
        $content = $response->streamedContent();
        $this->assertStringContainsString('Order number', $content);
        $this->assertStringContainsString('TB-9301', $content);
        $this->assertStringContainsString('Export Guy', $content);
    }

    // -------------------------------------------------- conversations

    public function test_client_conversations_search_and_status(): void
    {
        $c1 = Conversation::create(['page_id' => $this->page->id, 'psid' => 'psid-alpha', 'status' => 'bot']);
        $c1->messages()->create(['direction' => 'in', 'body' => 'Do you have red shoes?']);
        $c2 = Conversation::create(['page_id' => $this->page->id, 'psid' => 'psid-beta', 'status' => 'human']);
        $c2->messages()->create(['direction' => 'in', 'body' => 'I need a human agent']);

        $auth = $this->auth();

        $res = $auth->getJson('/api/client/conversations?search=red%20shoes')->assertOk();
        $this->assertCount(1, $res->json('data'));
        $this->assertSame('psid-alpha', $res->json('data.0.psid'));

        $res = $auth->getJson('/api/client/conversations?status=open')->assertOk();
        $this->assertCount(1, $res->json('data'));
        $this->assertSame('bot', $res->json('data.0.status'));

        $res = $auth->getJson('/api/client/conversations?status=closed')->assertOk();
        $this->assertCount(1, $res->json('data'));
        $this->assertSame('human', $res->json('data.0.status'));
    }

    // -------------------------------------------------- handoffs bulk

    public function test_handoffs_bulk_resolve(): void
    {
        $c1 = Conversation::create(['page_id' => $this->page->id, 'psid' => 'h1', 'status' => 'human', 'handoff_notes' => 'x']);
        $c2 = Conversation::create(['page_id' => $this->page->id, 'psid' => 'h2', 'status' => 'human', 'handoff_notes' => 'y']);

        // Another workspace's handoff must not be touched.
        $ws2 = Workspace::create(['name' => 'Other', 'slug' => 'other-'.uniqid()]);
        $page2 = Page::create(['workspace_id' => $ws2->id, 'page_id' => 'p2', 'name' => 'P2',
            'encrypted_token' => Crypt::encryptString('t')]);
        $other = Conversation::create(['page_id' => $page2->id, 'psid' => 'h3', 'status' => 'human']);

        $this->auth()->postJson('/api/client/handoffs/bulk-resolve', [
            'ids' => [$c1->id, $c2->id, $other->id],
        ])->assertOk()->assertJson(['resolved' => 2]);

        $this->assertSame('bot', $c1->fresh()->status);
        $this->assertSame('bot', $c2->fresh()->status);
        $this->assertSame('human', $other->fresh()->status);
    }

    // -------------------------------------------------- unanswered bulk + promote

    public function test_unanswered_bulk_resolve(): void
    {
        $q1 = UnansweredQuestion::create(['workspace_id' => $this->workspace->id, 'question' => 'Q1?']);
        $q2 = UnansweredQuestion::create(['workspace_id' => $this->workspace->id, 'question' => 'Q2?']);

        $this->auth()->postJson('/api/client/unanswered/bulk-resolve', [
            'ids' => [$q1->id, $q2->id],
        ])->assertOk()->assertJson(['resolved' => 2]);

        $this->assertNotNull($q1->fresh()->resolved_at);
        $this->assertNotNull($q2->fresh()->resolved_at);
    }

    public function test_unanswered_promote_faq(): void
    {
        $source = ProductSource::create([
            'workspace_id' => $this->workspace->id,
            'name' => 'Catalog', 'type' => 'manual',
            'knowledge_base' => [['question' => 'Old?', 'answer' => 'Old answer.']],
        ]);
        $q = UnansweredQuestion::create([
            'workspace_id' => $this->workspace->id,
            'question' => 'Do you deliver to Chattogram?',
        ]);

        $this->auth()->postJson('/api/client/unanswered/'.$q->id.'/promote-faq', [
            'answer' => 'Yes — delivery to Chattogram takes 2-3 days.',
        ])->assertOk()
            ->assertJsonPath('faq.question', 'Do you deliver to Chattogram?')
            ->assertJsonPath('faq.answer', 'Yes — delivery to Chattogram takes 2-3 days.');

        $kb = $source->fresh()->knowledge_base;
        $this->assertCount(2, $kb);
        $this->assertSame('question', array_key_first($kb[1]));
        $this->assertSame('Do you deliver to Chattogram?', $kb[1]['question']);
        $this->assertNotNull($q->fresh()->resolved_at);
    }

    public function test_unanswered_promote_faq_without_source_is_422(): void
    {
        $q = UnansweredQuestion::create([
            'workspace_id' => $this->workspace->id,
            'question' => 'Any source?',
        ]);

        $this->auth()->postJson('/api/client/unanswered/'.$q->id.'/promote-faq', [
            'answer' => 'An answer.',
        ])->assertStatus(422)->assertJson(['code' => 'no_product_source']);
    }

    // -------------------------------------------------- product CSV

    private function sourceWithCatalog(array $catalog): ProductSource
    {
        return ProductSource::create([
            'workspace_id' => $this->workspace->id,
            'name' => 'Catalog', 'type' => 'manual',
            'config' => ['catalog' => $catalog],
        ]);
    }

    public function test_product_export_csv(): void
    {
        $this->sourceWithCatalog([
            ['id' => 'p1', 'name' => 'Backpack', 'price' => 1499, 'category' => 'bags'],
        ]);

        $response = $this->auth()->get('/api/client/product-source/export');
        $response->assertOk();
        $content = $response->streamedContent();
        $this->assertStringContainsString('Backpack', $content);
        $this->assertStringContainsString('1499', $content);
    }

    public function test_product_import_csv_validates_and_merges(): void
    {
        $this->sourceWithCatalog([
            ['id' => 'p1', 'name' => 'Backpack', 'price' => 1499],
        ]);

        $csv = "id,name,price,category\n"
            ."p1,Backpack Pro,1599,bags\n"
            .",New Mug,349,home\n"
            ."p9,,100,home\n"; // missing name → skipped with error

        $file = UploadedFile::fake()->createWithContent('products.csv', $csv, 'text/csv');

        $response = $this->auth()->post('/api/client/product-source/import', ['file' => $file]);
        $response->assertOk()
            ->assertJson(['created' => 1, 'updated' => 1, 'skipped' => 1]);
        $this->assertCount(1, $response->json('errors'));
        $this->assertSame(4, $response->json('errors.0.row'));

        $catalog = ProductSource::where('workspace_id', $this->workspace->id)->first()->config['catalog'];
        $this->assertCount(2, $catalog);
        $byId = collect($catalog)->keyBy('id');
        $this->assertSame('Backpack Pro', $byId['p1']['name']);
        $this->assertSame('1599', (string) $byId['p1']['price']);
    }

    public function test_product_bulk_delete(): void
    {
        $this->sourceWithCatalog([
            ['id' => 'p1', 'name' => 'A', 'price' => 10],
            ['id' => 'p2', 'name' => 'B', 'price' => 20],
            ['id' => 'p3', 'name' => 'C', 'price' => 30],
        ]);

        $this->auth()->postJson('/api/client/product-source/products/bulk-delete', [
            'ids' => ['p1', 'p3'],
        ])->assertOk()->assertJson(['deleted' => 2]);

        $catalog = ProductSource::where('workspace_id', $this->workspace->id)->first()->config['catalog'];
        $this->assertCount(1, $catalog);
        $this->assertSame('p2', $catalog[0]['id']);
    }

    // -------------------------------------------------- pages repair

    public function test_page_repair_webhook(): void
    {
        // Single Http::fake registration for this test.
        Http::fake([
            'graph.facebook.com*/subscribed_apps' => Http::response(['success' => true], 200),
            'graph.facebook.com*' => Http::response([], 200),
        ]);

        $this->page->update(['webhook_subscribed' => false]);

        $this->auth()->postJson('/api/client/pages/'.$this->page->id.'/repair-webhook')
            ->assertOk()
            ->assertJson(['ok' => true]);

        $this->assertTrue((bool) $this->page->fresh()->webhook_subscribed);
    }

    // -------------------------------------------------- pagination audit spot checks

    public function test_index_endpoints_support_per_page(): void
    {
        $auth = $this->auth();

        // Client carts + coupons + payment-requests.
        $auth->getJson('/api/client/carts?per_page=5')->assertOk()
            ->assertJsonPath('meta.per_page', 5);
        $auth->getJson('/api/client/coupons?per_page=7')->assertOk()
            ->assertJsonPath('per_page', 7); // raw Laravel paginator shape
        $auth->getJson('/api/client/payment-requests?per_page=3')->assertOk()
            ->assertJsonPath('meta.per_page', 3);
        $auth->getJson('/api/client/unanswered?per_page=4')->assertOk()
            ->assertJsonPath('meta.per_page', 4);
        $auth->getJson('/api/client/pages?per_page=6')->assertOk()
            ->assertJsonPath('meta.per_page', 6);

        // Admin endpoints.
        $admin = $this->adminAuth();
        $admin->getJson('/api/admin/users?per_page=8')->assertOk()
            ->assertJsonPath('meta.per_page', 8);
        $admin->getJson('/api/admin/workspaces?per_page=9')->assertOk();
        $admin->getJson('/api/admin/billing/audit?per_page=11')->assertOk();
        $admin->getJson('/api/admin/queue?per_page=12')->assertOk()
            ->assertJsonPath('meta.per_page', 12);
    }
}
