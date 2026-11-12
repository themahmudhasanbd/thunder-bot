<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\Order;
use App\Models\Page;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ThunderBot\ChatCompletionsProvider;
use App\Services\ThunderBot\ContextBuilder;
use App\Services\ThunderBot\CouponService;
use App\Services\ThunderBot\StoreTools;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

class CouponTest extends TestCase
{
    use RefreshDatabase;

    protected Workspace $workspace;
    protected Workspace $otherWorkspace;
    protected Page $page;
    protected Conversation $conversation;
    protected string $clientToken;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('messenger.ai_key', 'test-key');
        Config::set('messenger.ai_base_url', 'https://openrouter.ai/api/v1');

        $this->workspace = Workspace::create(['name' => 'Coupon Store', 'slug' => 'coupon-'.uniqid()]);
        $this->otherWorkspace = Workspace::create(['name' => 'Other Store', 'slug' => 'other-'.uniqid()]);
        $this->page = Page::create([
            'workspace_id' => $this->workspace->id,
            'page_id' => '1116210354903332',
            'name' => 'Coupon Page',
            'encrypted_token' => Crypt::encryptString('fake-page-token'),
            'bot_enabled' => true,
        ]);
        $this->conversation = Conversation::create([
            'page_id' => $this->page->id,
            'psid' => 'coupon-1',
            'status' => 'bot',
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

    protected function makeCoupon(array $overrides = []): Coupon
    {
        return Coupon::create(array_merge([
            'workspace_id' => $this->workspace->id,
            'code' => 'EID20',
            'type' => 'percent',
            'value' => 20,
            'is_active' => true,
        ], $overrides));
    }

    // ---------- API ----------

    public function test_create_coupon_returns_201(): void
    {
        $res = $this->auth()->postJson('/api/client/coupons', [
            'code' => 'eid20', 'type' => 'percent', 'value' => 20,
            'min_order_amount' => 500, 'max_uses' => 100,
        ]);
        $res->assertCreated();
        $this->assertSame('EID20', $res->json('coupon.code')); // uppercased
        $this->assertDatabaseHas('coupons', ['code' => 'EID20', 'workspace_id' => $this->workspace->id]);
    }

    public function test_duplicate_code_same_workspace_rejected(): void
    {
        $this->makeCoupon(['code' => 'EID20']);
        $res = $this->auth()->postJson('/api/client/coupons', [
            'code' => 'eid20', 'type' => 'fixed', 'value' => 50,
        ]);
        $res->assertStatus(422);
    }

    public function test_same_code_different_workspace_allowed(): void
    {
        $this->makeCoupon(['code' => 'EID20']);
        Coupon::create([
            'workspace_id' => $this->otherWorkspace->id,
            'code' => 'EID20', 'type' => 'fixed', 'value' => 50, 'is_active' => true,
        ]);
        $this->assertDatabaseHas('coupons', ['code' => 'EID20', 'workspace_id' => $this->otherWorkspace->id]);
    }

    public function test_percent_over_100_rejected(): void
    {
        $res = $this->auth()->postJson('/api/client/coupons', [
            'code' => 'BIG', 'type' => 'percent', 'value' => 150,
        ]);
        $res->assertStatus(422);
    }

    public function test_list_is_workspace_scoped(): void
    {
        $this->makeCoupon(['code' => 'MINE']);
        Coupon::create(['workspace_id' => $this->otherWorkspace->id, 'code' => 'THEIRS', 'type' => 'fixed', 'value' => 10, 'is_active' => true]);
        $res = $this->auth()->getJson('/api/client/coupons');
        $res->assertOk();
        $codes = collect($res->json('data'))->pluck('code')->all();
        $this->assertContains('MINE', $codes);
        $this->assertNotContains('THEIRS', $codes);
    }

    public function test_update_and_delete_scoped(): void
    {
        $mine = $this->makeCoupon(['code' => 'MINE']);
        $theirs = Coupon::create(['workspace_id' => $this->otherWorkspace->id, 'code' => 'THEIRS', 'type' => 'fixed', 'value' => 10, 'is_active' => true]);

        $this->auth()->putJson("/api/client/coupons/{$theirs->id}", ['value' => 99])->assertNotFound();
        $this->auth()->delete("/api/client/coupons/{$theirs->id}")->assertNotFound();

        $this->auth()->putJson("/api/client/coupons/{$mine->id}", ['value' => 25])->assertOk();
        $this->assertEqualsWithDelta(25.0, (float) Coupon::find($mine->id)->value, 0.001);

        $this->auth()->delete("/api/client/coupons/{$mine->id}")->assertOk();
        $this->assertDatabaseMissing('coupons', ['id' => $mine->id]);
    }

    public function test_redemptions_endpoint(): void
    {
        $coupon = $this->makeCoupon(['code' => 'USED']);
        CouponRedemption::create([
            'coupon_id' => $coupon->id, 'workspace_id' => $this->workspace->id,
            'customer_phone' => '01700000000', 'amount_discounted' => 100,
        ]);
        $res = $this->auth()->getJson("/api/client/coupons/{$coupon->id}/redemptions");
        $res->assertOk();
        $this->assertSame(1, $res->json('total'));
    }

    // ---------- Validation math ----------

    public function test_percent_discount_math(): void
    {
        $c = $this->makeCoupon(['type' => 'percent', 'value' => 10]);
        $r = $c->validateForOrder(1000, '01700000000');
        $this->assertTrue($r['ok']);
        $this->assertSame(100.0, $r['discount']);
    }

    public function test_fixed_discount_capped_at_subtotal(): void
    {
        $c = $this->makeCoupon(['type' => 'fixed', 'value' => 500]);
        $r = $c->validateForOrder(300, '01700000000');
        $this->assertTrue($r['ok']);
        $this->assertSame(300.0, $r['discount']);
    }

    public function test_expired_coupon_invalid(): void
    {
        $c = $this->makeCoupon(['ends_at' => now()->subDay()]);
        $r = $c->validateForOrder(1000, '01700000000');
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('expired', $r['reason']);
    }

    public function test_max_uses_exhausted_invalid(): void
    {
        $c = $this->makeCoupon(['max_uses' => 2, 'used_count' => 2]);
        $r = $c->validateForOrder(1000, '01700000000');
        $this->assertFalse($r['ok']);
    }

    public function test_min_order_not_met_invalid(): void
    {
        $c = $this->makeCoupon(['min_order_amount' => 500]);
        $r = $c->validateForOrder(400, '01700000000');
        $this->assertFalse($r['ok']);
    }

    public function test_per_customer_limit_enforced(): void
    {
        $c = $this->makeCoupon(['per_customer_limit' => 1]);
        CouponRedemption::create([
            'coupon_id' => $c->id, 'workspace_id' => $this->workspace->id,
            'customer_phone' => '01700000000', 'amount_discounted' => 50,
        ]);
        $r = $c->validateForOrder(1000, '01700000000');
        $this->assertFalse($r['ok']);
        // different phone still fine
        $r2 = $c->validateForOrder(1000, '01800000000');
        $this->assertTrue($r2['ok']);
    }

    public function test_inactive_coupon_invalid(): void
    {
        $c = $this->makeCoupon(['is_active' => false]);
        $r = $c->validateForOrder(1000, '01700000000');
        $this->assertFalse($r['ok']);
    }

    // ---------- Redeem ----------

    protected function makeOrder(float $total = 1000): Order
    {
        return Order::create([
            'workspace_id' => $this->workspace->id,
            'customer_name' => 'Rahim', 'customer_phone' => '01700000000',
            'customer_address' => 'Dhaka',
            'items' => [['name' => 'Bag', 'price' => $total, 'qty' => 1, 'line_total' => $total]],
            'total' => $total,
        ]);
    }

    public function test_redeem_applies_discount_and_records(): void
    {
        $coupon = $this->makeCoupon(['type' => 'percent', 'value' => 10]);
        $order = $this->makeOrder(1000);

        $discount = CouponService::redeem($coupon, $order, '01700000000');

        $this->assertSame(100.0, $discount);
        $order->refresh();
        $this->assertSame('EID20', $order->coupon_code);
        $this->assertEqualsWithDelta(100.0, (float) $order->discount_amount, 0.001);
        $this->assertEqualsWithDelta(900.0, (float) $order->total, 0.001);
        $this->assertSame(1, $coupon->fresh()->used_count);
        $this->assertDatabaseHas('coupon_redemptions', [
            'coupon_id' => $coupon->id, 'order_id' => $order->id, 'amount_discounted' => 100,
        ]);
    }

    public function test_preview_unknown_code(): void
    {
        $r = CouponService::preview($this->workspace->id, 'NOPE', 1000);
        $this->assertFalse($r['ok']);
    }

    // ---------- AI tool ----------

    public function test_validate_coupon_tool(): void
    {
        $this->makeCoupon(['code' => 'EID20', 'type' => 'percent', 'value' => 10]);
        $res = StoreTools::execute('validate_coupon', ['code' => 'eid20', 'order_total' => 1000], null, $this->conversation, true);
        $this->assertTrue($res['ok']);
        $this->assertSame('EID20', $res['code']);
        $this->assertSame(100.0, $res['discount_amount']);
    }

    public function test_validate_coupon_tool_invalid(): void
    {
        $res = StoreTools::execute('validate_coupon', ['code' => 'BOGUS'], null, $this->conversation, true);
        $this->assertFalse($res['ok']);
        $this->assertNotEmpty($res['reason']);
    }

    public function test_coupon_layer_in_context_builder(): void
    {
        $this->makeCoupon(['code' => 'EID20', 'type' => 'percent', 'value' => 20]);
        $builder = new ContextBuilder($this->conversation->fresh(), new ChatCompletionsProvider);
        $messages = $builder->build('coupon ase?', []);
        $system = $messages[0]['content'];
        $this->assertStringContainsString('ACTIVE COUPONS', $system);
        $this->assertStringContainsString('EID20', $system);
        $this->assertStringContainsString('20% off', $system);
    }

    public function test_coupon_layer_absent_without_coupons(): void
    {
        $builder = new ContextBuilder($this->conversation->fresh(), new ChatCompletionsProvider);
        $messages = $builder->build('hi', []);
        $this->assertStringNotContainsString('ACTIVE COUPONS', $messages[0]['content']);
    }
}
