<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderInventoryService;
use App\Services\PayPalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class PayPalReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_reconciliation_completes_paid_orders_and_releases_failed_orders(): void
    {
        $paidOrder = $this->reservedOrder('PAYPAL-PAID');
        $voidedOrder = $this->reservedOrder('PAYPAL-VOIDED');
        $declinedOrder = $this->reservedOrder('PAYPAL-DECLINED');
        $paidProduct = $paidOrder->items()->firstOrFail()->product;
        $voidedProduct = $voidedOrder->items()->firstOrFail()->product;
        $declinedProduct = $declinedOrder->items()->firstOrFail()->product;

        $this->mock(PayPalService::class, function ($mock) use ($paidOrder, $voidedOrder, $declinedOrder): void {
            $mock->shouldReceive('inspectOrder')->times(3)->andReturnUsing(
                function (Order $order) use ($paidOrder, $voidedOrder, $declinedOrder): array {
                    if ($order->id === $paidOrder->id) {
                        return ['status' => 'COMPLETED', 'capture_id' => 'CAPTURE-RECONCILED'];
                    }

                    return ['status' => $order->id === $voidedOrder->id ? 'VOIDED' : 'DECLINED'];
                }
            );
        });

        Artisan::call('paypal:reconcile-orders');

        $this->assertSame('processing', $paidOrder->fresh()->status);
        $this->assertSame(1, (int) $paidOrder->fresh()->payment_status);
        $this->assertSame(9, $paidProduct->fresh()->quantity);
        $this->assertSame('decline', $voidedOrder->fresh()->status);
        $this->assertSame(10, $voidedProduct->fresh()->quantity);
        $this->assertSame('decline', $declinedOrder->fresh()->status);
        $this->assertSame(10, $declinedProduct->fresh()->quantity);
    }

    private function reservedOrder(string $paypalOrderId): Order
    {
        $brand = Brand::create(['name' => 'Brand '.$paypalOrderId, 'slug' => 'brand-'.strtolower($paypalOrderId)]);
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
            'paypal_order_id' => $paypalOrderId,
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
