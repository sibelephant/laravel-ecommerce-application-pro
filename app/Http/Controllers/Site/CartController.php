<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Services\CartService;

class CartController extends Controller
{
    public function __construct(private CartService $cart)
    {
    }

    public function getCart()
    {
        return view('site.pages.cart');
    }

    public function removeItem($id)
    {
        $this->cart->remove($id);

        if ($this->cart->isEmpty()) {
            return redirect('/');
        }
        return redirect()->back()->with('message', 'Item removed from cart successfully.');
    }

    public function clearCart()
    {
        $this->cart->clear();

        return redirect('/');
    }
}
