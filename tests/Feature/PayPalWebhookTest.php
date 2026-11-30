<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderInventoryService;
use App\Services\PayPalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Tests\TestCase;

class PayPalWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_unverified_webhook_is_rejected_without_completing_the_order(): void
    {
        $order = $this->reservedOrder();

        $this->mock(PayPalService::class, function ($mock): void {
            $mock->shouldReceive('verifyWebhookSignature')->once()->andReturn(false);
            $mock->shouldNotReceive('captureFromWebhook');
        });

        $this->postJson('/api/webhooks/paypal', $this->event($order))
            ->assertBadRequest();

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertDatabaseCount('paypal_webhook_events', 0);
    }

    public function test_temporary_signature_verification_failure_returns_retryable_response(): void
    {
        $order = $this->reservedOrder();
        $this->mock(PayPalService::class, function ($mock): void {
            $mock->shouldReceive('verifyWebhookSignature')
                ->once()
                ->andThrow(new ConnectionException('PayPal is unavailable.'));
            $mock->shouldNotReceive('captureFromWebhook');
        });

        $this->postJson('/api/webhooks/paypal', $this->event($order))
            ->assertStatus(503);

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertDatabaseCount('paypal_webhook_events', 0);
    }

    public function test_duplicate_verified_webhook_completes_order_and_commits_inventory_once(): void
    {
        $order = $this->reservedOrder();
        $product = $order->items()->firstOrFail()->product;
        $this->mock(PayPalService::class, function ($mock): void {
            $mock->shouldReceive('verifyWebhookSignature')->twice()->andReturn(true);
            $mock->shouldReceive('captureFromWebhook')->twice()->andReturn([
                'capture_id' => 'CAPTURE-WEBHOOK-1',
            ]);
        });

        $event = $this->event($order);
        $this->postJson('/api/webhooks/paypal', $event)->assertNoContent();
        $this->postJson('/api/webhooks/paypal', $event)->assertNoContent();

        $this->assertSame('processing', $order->fresh()->status);
        $this->assertSame(1, (int) $order->fresh()->payment_status);
        $this->assertSame(9, $product->fresh()->quantity);
        $this->assertDatabaseCount('paypal_webhook_events', 1);
    }

    private function event(Order $order): array
    {
        return [
            'id' => 'WH-EVENT-1',
            'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
            'resource' => [
                'supplementary_data' => [
                    'related_ids' => ['order_id' => $order->paypal_order_id],
                ],
            ],
        ];
    }

    private function reservedOrder(): Order
    {
        $brand = Brand::create(['name' => 'Example Brand', 'slug' => 'example-brand']);
        $product = Product::create([
            'brand_id' => $brand->id,
            'sku' => 'SKU-'.uniqid(),
            'name' => 'Example Product',
            'slug' => 'example-product-'.uniqid(),
            'quantity' => 10,
            'price' => '10.00',
            'sale_price' => '10.00',
            'status' => true,
        ]);
        $order = Order::create([
            'order_number' => 'ORD-'.uniqid(),
            'paypal_order_id' => 'PAYPAL-'.uniqid(),
            'user_id' => User::factory()->create()->id,
            'status' => 'pending',
            'grand_total' => '10.00',
            'item_count' => 1,
            'payment_status' => false,
            'first_name' => 'Casey',
            'last_name' => 'Customer',
            'address' => '1 Example Street',
            'city' => 'London',
            'country' => 'United Kingdom',
            'post_code' => 'AB1 2CD',
            'phone_number' => '020 0000 0000',
        ]);
        $order->items()->create([
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => '10.00',
            'attribute_ids' => [],
        ]);

        app(OrderInventoryService::class)->reserve($order);

        return $order;
    }
}
