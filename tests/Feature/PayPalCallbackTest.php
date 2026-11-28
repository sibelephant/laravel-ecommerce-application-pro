<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Services\CartService;
use App\Services\PayPalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
            ->assertNotFound();
    }

    public function test_callback_captures_only_the_matching_pending_order(): void
    {
        $user = User::factory()->create();
        $order = $this->order($user, 'PAYPAL-ORDER-2');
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

        $cart->add('later-line', 3, 'Later product', 30, 1);
        $this->actingAs($user)
            ->get(route('checkout.payment.complete', ['token' => $order->paypal_order_id]))
            ->assertOk();
        $this->assertArrayHasKey('new-line', session('cart.items'));
        $this->assertArrayHasKey('later-line', session('cart.items'));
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
}
