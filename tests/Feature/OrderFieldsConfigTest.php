<?php

namespace Tests\Feature;

use App\Models\Page;
use App\Models\ProductSource;
use App\Models\Workspace;
use App\Services\ThunderBot\CatalogValidator;
use App\Services\ThunderBot\ManualCatalogAdapter;
use App\Services\ThunderBot\StoreTools;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OrderFieldsConfigTest extends TestCase
{
    use RefreshDatabase;

    protected function makeAdapter(array $orderFields = []): ManualCatalogAdapter
    {
        $workspace = Workspace::create(['name' => 'OrderFields WS', 'slug' => 'orderfields-' . uniqid()]);
        Page::create([
            'workspace_id' => $workspace->id,
            'page_id' => '99' . str_pad((string) random_int(1, 99999999999999), 14, '0', STR_PAD_LEFT),
            'name' => 'Test Page',
            'encrypted_token' => Crypt::encryptString('fake-page-token'),
            'webhook_subscribed' => true,
            'bot_enabled' => true,
        ]);
        $source = ProductSource::create([
            'workspace_id' => $workspace->id,
            'type' => 'manual',
            'name' => 'Test Store',
            'config' => array_merge(
                ['catalog' => [
                    ['id' => 'p1', 'name' => 'Widget', 'price' => 500, 'currency' => '৳'],
                ]],
                $orderFields ? ['order_fields' => $orderFields] : []
            ),
            'bot_persona' => 'Test persona.',
        ]);

        return new ManualCatalogAdapter($source);
    }

    protected function orderPayload(array $customer): array
    {
        return [
            'items' => [['product_id' => 'p1', 'qty' => 1]],
            'customer' => $customer,
        ];
    }

    public function test_tool_schema_defaults_to_all_fields_required(): void
    {
        $def = $this->createOrderDefinition(StoreTools::definitions());
        $this->assertSame(['name', 'phone', 'address'], $def['function']['parameters']['properties']['customer']['required']);
        $this->assertStringContainsString('name, phone and delivery address', $def['function']['description']);
    }

    public function test_tool_schema_follows_configured_order_fields(): void
    {
        $def = $this->createOrderDefinition(StoreTools::definitions(['address' => 'optional']));
        $this->assertSame(['name', 'phone'], $def['function']['parameters']['properties']['customer']['required']);
        $this->assertStringContainsString('name, phone', $def['function']['description']);
        $this->assertStringNotContainsString('address', $def['function']['description']);
    }

    public function test_adapter_rejects_missing_required_field_by_default(): void
    {
        $result = $this->makeAdapter()->createOrder($this->orderPayload(['name' => 'A', 'phone' => '01']));
        $this->assertArrayHasKey('error', $result);
        $this->assertStringContainsString('customer_address', $result['error']);
    }

    public function test_adapter_accepts_missing_optional_field(): void
    {
        $result = $this->makeAdapter(['address' => 'optional'])
            ->createOrder($this->orderPayload(['name' => 'A', 'phone' => '01']), true);
        $this->assertArrayNotHasKey('error', $result);
    }

    public function test_adapter_still_rejects_missing_required_field_with_config(): void
    {
        $result = $this->makeAdapter(['address' => 'optional'])
            ->createOrder($this->orderPayload(['name' => 'A']));
        $this->assertArrayHasKey('error', $result);
        $this->assertStringContainsString('customer_phone', $result['error']);
    }

    public function test_validate_order_fields_accepts_valid_config(): void
    {
        $this->assertSame(
            ['name' => 'required', 'phone' => 'optional', 'address' => 'required'],
            CatalogValidator::validateOrderFields(['phone' => 'optional'])
        );
    }

    public function test_validate_order_fields_rejects_bad_value(): void
    {
        $this->expectException(ValidationException::class);
        CatalogValidator::validateOrderFields(['name' => 'sometimes']);
    }

    public function test_validate_order_fields_requires_at_least_one_required(): void
    {
        $this->expectException(ValidationException::class);
        CatalogValidator::validateOrderFields(['name' => 'optional', 'phone' => 'optional', 'address' => 'optional']);
    }

    protected function createOrderDefinition(array $definitions): array
    {
        foreach ($definitions as $def) {
            if (($def['function']['name'] ?? null) === 'create_order') {
                return $def;
            }
        }
        $this->fail('create_order tool not found');
    }

    public function test_adapter_creates_real_order_with_missing_optional_field(): void
    {
        $result = $this->makeAdapter(['address' => 'optional'])
            ->createOrder($this->orderPayload(['name' => 'A', 'phone' => '01']));

        $this->assertArrayNotHasKey('error', $result);
        $this->assertTrue($result['ok'] ?? false);
        $this->assertArrayNotHasKey('dry_run', $result);

        $order = \App\Models\Order::where('order_number', $result['order_number'])->first();
        $this->assertNotNull($order);
        $this->assertSame('A', $order->customer_name);
        $this->assertSame('01', $order->customer_phone);
        $this->assertSame('', $order->customer_address);
    }
}