<?php

namespace Tests\Feature;

use App\Models\Attribute;
use App\Models\Brand;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\User;
use App\Services\CartService;
use App\Services\OrderInventoryService;
use App\Services\PayPalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;
use Tests\TestCase;

class PayPalCallbackTest extends TestCase
{
    use RefreshDatabase;

    public function test_callback_rejects_an_order_owned_by_another_user(): void
    {
        $owner = User::factory()->create();
        $visitor = User::factory()->create();
        $order = $this->order($owner, 'PAYPAL-ORDER-1');

        $this->mock(PayPalService::class, function ($mock): void {
            $mock->shouldNotReceive('completePayment');
        });

        $this->actingAs($visitor)
            ->get(route('checkout.payment.complete', ['token' => $order->paypal_order_id]))
            ->assertNotFound();
    }

    public function test_callback_rejects_an_order_that_is_not_pending(): void
    {
        $user = User::factory()->create();
        $order = $this->order($user, 'PAYPAL-ORDER-DECLINED');
        $order->update(['status' => 'decline']);

        $this->mock(PayPalService::class, function ($mock): void {
            $mock->shouldNotReceive('completePayment');
        });

        $this->actingAs($user)
            ->get(route('checkout.payment.complete', ['token' => $order->paypal_order_id]))
            ->assertRedirect(route('checkout.index'));
    }

    public function test_callback_captures_only_the_matching_pending_order(): void
    {
        $user = User::factory()->create();
        $order = $this->order($user, 'PAYPAL-ORDER-2');
        $product = $this->product();
        $order->items()->create([
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => '10.00',
            'attribute_ids' => [],
        ]);
        $cart = app(CartService::class);
        $cart->add('purchased-line', 1, 'Purchased product', 10, 1);
        $cart->rememberOrderItems($order->id, ['purchased-line']);
        $cart->add('new-line', 2, 'New product', 20, 1);

        $this->mock(PayPalService::class, function ($mock): void {
            $mock->shouldReceive('completePayment')
                ->once()
                ->andReturn(['capture_id' => 'CAPTURE-2']);
        });

        $this->actingAs($user)
            ->get(route('checkout.payment.complete', ['token' => $order->paypal_order_id]))
            ->assertOk()
            ->assertSee($order->order_number);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'processing',
            'payment_status' => 1,
            'payment_method' => 'PayPal - CAPTURE-2',
        ]);
        $this->assertArrayNotHasKey('purchased-line', session('cart.items'));
        $this->assertArrayHasKey('new-line', session('cart.items'));
        $this->assertSame(9, $product->fresh()->quantity);

        $cart->add('later-line', 3, 'Later product', 30, 1);
        $this->actingAs($user)
            ->get(route('checkout.payment.complete', ['token' => $order->paypal_order_id]))
            ->assertOk();
        $this->assertArrayHasKey('new-line', session('cart.items'));
        $this->assertArrayHasKey('later-line', session('cart.items'));
        $this->assertSame(9, $product->fresh()->quantity);
    }

    public function test_failed_payment_releases_product_and_option_inventory_once(): void
    {
        $user = User::factory()->create();
        $product = $this->product();
        $attribute = Attribute::create([
            'code' => 'color',
            'name' => 'Color',
            'frontend_type' => 'select',
        ]);
        $option = ProductAttribute::create([
            'attribute_id' => $attribute->id,
            'product_id' => $product->id,
            'value' => 'Blue',
            'price' => '0.00',
            'quantity' => 2,
        ]);
        $order = $this->order($user, 'PAYPAL-ORDER-INVENTORY');
        $order->items()->create([
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => '10.00',
            'attribute_ids' => [$option->id],
        ]);
        $inventory = app(OrderInventoryService::class);

        $inventory->reserve($order);
        $this->assertSame(9, $product->fresh()->quantity);
        $this->assertSame(1, $option->fresh()->quantity);
        $this->assertSame('reserved', $order->fresh()->inventory_status);

        $this->assertTrue($inventory->releaseAfterConfirmedFailure($order));
        $this->assertTrue($inventory->releaseAfterConfirmedFailure($order));
        $this->assertSame(10, $product->fresh()->quantity);
        $this->assertSame(2, $option->fresh()->quantity);
        $this->assertSame('released', $order->fresh()->inventory_status);
        $this->assertSame('decline', $order->fresh()->status);
    }

    public function test_capture_timeout_keeps_reserved_inventory_for_reconciliation(): void
    {
        $user = User::factory()->create();
        $order = $this->order($user, 'PAYPAL-ORDER-TIMEOUT');
        $checkoutKey = (string) Str::uuid();
        $order->update(['checkout_key' => $checkoutKey]);
        $product = $this->product();
        $order->items()->create([
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => '10.00',
            'attribute_ids' => [],
        ]);
        $this->mock(PayPalService::class, function ($mock): void {
            $mock->shouldReceive('completePayment')
                ->once()
                ->andThrow(new ConnectionException('PayPal request timed out.'));
        });
        session([
            'cart.checkout_key' => $checkoutKey,
            'cart.checkout_signature' => 'quote-signature',
        ]);

        $this->actingAs($user)
            ->get(route('checkout.payment.complete', ['token' => $order->paypal_order_id]))
            ->assertStatus(202)
            ->assertViewIs('site.pages.payment-pending')
            ->assertSee('Do not start another order.');

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame('reserved', $order->fresh()->inventory_status);
        $this->assertSame(9, $product->fresh()->quantity);
        $this->actingAs($user)
            ->get(route('checkout.index'))
            ->assertOk()
            ->assertViewIs('site.pages.payment-pending');
    }

    public function test_capture_does_not_start_when_inventory_cannot_be_reserved(): void
    {
        $user = User::factory()->create();
        $order = $this->order($user, 'PAYPAL-ORDER-OUT-OF-STOCK');
        $product = $this->product();
        $product->update(['quantity' => 0]);
        $order->items()->create([
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => '10.00',
            'attribute_ids' => [],
        ]);
        $this->mock(PayPalService::class, function ($mock): void {
            $mock->shouldNotReceive('completePayment');
        });

        $this->actingAs($user)
            ->get(route('checkout.payment.complete', ['token' => $order->paypal_order_id]))
            ->assertRedirect(route('checkout.index'));

        $this->assertSame('decline', $order->fresh()->status);
        $this->assertSame('not_reserved', $order->fresh()->inventory_status);
        $this->assertSame(0, $product->fresh()->quantity);
    }

    private function order(User $user, string $paypalOrderId): Order
    {
        return Order::create([
            'order_number' => 'ORD-'.uniqid(),
            'paypal_order_id' => $paypalOrderId,
            'user_id' => $user->id,
            'status' => 'pending',
            'grand_total' => '42.50',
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
    }

    private function product(): Product
    {
        $brand = Brand::create(['name' => 'Example Brand', 'slug' => 'example-brand']);

        return Product::create([
            'brand_id' => $brand->id,
            'sku' => 'SKU-'.uniqid(),
            'name' => 'Example Product',
            'slug' => 'example-product-'.uniqid(),
            'quantity' => 10,
            'price' => '10.00',
            'sale_price' => '10.00',
            'status' => true,
        ]);
    }
}
