<?php

namespace Tests\Unit;

use App\Services\CartService;
use Tests\TestCase;

class CartServiceTest extends TestCase
{
    public function test_it_keeps_items_in_the_session_and_calculates_totals(): void
    {
        $cart = app(CartService::class);
        $cart->add('product-1', 1, 'Keyboard', 24.50, 2, ['color' => 'black']);

        $this->assertSame(1, $cart->getContent()->count());
        $this->assertSame(49.0, $cart->getSubTotal());
        $this->assertSame(2, $cart->getTotalQuantity());
        $this->assertSame(['color' => 'black'], $cart->getContent()->first()->attributes);

        $cart->remove('product-1');

        $this->assertTrue($cart->isEmpty());
    }

    public function test_it_clears_all_cart_items(): void
    {
        $cart = app(CartService::class);
        $cart->add('product-1', 1, 'Keyboard', 24.50, 1);
        $cart->add('product-2', 2, 'Mouse', 12.00, 1);

        $cart->clear();

        $this->assertTrue($cart->isEmpty());
    }
}
