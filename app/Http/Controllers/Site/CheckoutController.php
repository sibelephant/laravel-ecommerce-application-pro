<?php

namespace App\Http\Controllers\Site;

use App\Models\Order;
use Illuminate\Http\Request;
use App\Services\PayPalService;
use App\Contracts\OrderContract;
use App\Http\Controllers\Controller;
use App\Services\CartService;
use App\Http\Requests\PlaceOrderRequest;
use Illuminate\Validation\ValidationException;
use App\Services\OrderInventoryService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use UnexpectedValueException;

class CheckoutController extends Controller
{
    protected $payPal;

    protected $orderRepository;

    protected $cart;

    protected $inventory;

    public function __construct(
        OrderContract $orderRepository,
        PayPalService $payPal,
        CartService $cart,
        OrderInventoryService $inventory
    ) {
        $this->payPal = $payPal;
        $this->orderRepository = $orderRepository;
        $this->cart = $cart;
        $this->inventory = $inventory;
    }

    public function getCheckout()
    {
        $currentKey = $this->cart->currentCheckoutKey();
        if ($currentKey) {
            $previousOrder = Order::where('checkout_key', $currentKey)
                ->where('user_id', auth()->id())
                ->first();
            if ($previousOrder?->payment_status) {
                $this->cart->clearItemsForOrder($previousOrder->id);
            } elseif ($previousOrder
                && $previousOrder->status === 'pending'
                && $previousOrder->inventory_status === 'reserved') {
                return view('site.pages.payment-pending', ['order' => $previousOrder]);
            } elseif ($previousOrder && $previousOrder->status !== 'pending') {
                $this->cart->clearCheckoutKey();
            }
        }

        if ($this->cart->isEmpty()) {
            return redirect()->route('checkout.cart')->with('error', 'Your shopping cart is empty.');
        }

        try {
            $cartTotal = $this->orderRepository->quoteCart();
        } catch (ValidationException $exception) {
            return redirect()->route('checkout.cart')
                ->with('error', $exception->errors()['cart'][0] ?? 'Your cart is no longer available.');
        }

        $signature = $this->cart->getQuoteSignature()
            ?? throw new RuntimeException('Checkout could not create a cart quote.');
        $checkoutKey = $this->cart->checkoutKeyFor($signature);
        return view('site.pages.checkout', compact('cartTotal', 'checkoutKey'));
    }

    public function placeOrder(PlaceOrderRequest $request)
    {
        if ($this->cart->isEmpty()) {
            return redirect()->route('checkout.cart')->with('error', 'Your shopping cart is empty.');
        }

        $validated = $request->validated();
        $checkoutKey = $validated['checkout_key'];
        unset($validated['checkout_key']);

        if (!$this->cart->hasCheckoutKey($checkoutKey)) {
            throw ValidationException::withMessages([
                'checkout_key' => 'Your checkout session has expired. Review your order and try again.',
            ]);
        }

        $order = $this->orderRepository->storeOrderDetails(
            $validated,
            (int) $request->user()->id,
            $checkoutKey
        );

        if ($order->payment_status) {
            $this->cart->clearItemsForOrder($order->id);

            return view('site.pages.success', compact('order'));
        }

        try {
            $payment = $this->payPal->createOrder($order);
        } catch (ConnectionException|RequestException|UnexpectedValueException $exception) {
            Log::warning('PayPal order creation failed.', [
                'order_id' => $order->id,
                'exception' => $exception::class,
            ]);

            return redirect()->route('checkout.index')
                ->with('error', 'We could not start your payment. Please try again.');
        }

        if ($order->paypal_order_id !== null && $order->paypal_order_id !== $payment['id']) {
            throw new UnexpectedValueException('PayPal returned a different order for the same checkout attempt.');
        }

        if ($order->paypal_order_id === null) {
            $order->paypal_order_id = $payment['id'];
            $order->save();
        }

        $this->cart->rememberOrderItems($order->id, $this->cart->getContent()->pluck('id')->all());

        return redirect()->away($payment['approval_url']);
    }

    public function complete(Request $request)
    {
        $token = $request->validate([
            'token' => ['required', 'string', 'max:255'],
        ])['token'];
        $order = Order::where('paypal_order_id', $token)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();
        if ($order->status === 'processing' && $order->payment_status) {
            $this->cart->clearItemsForOrder($order->id);

            return view('site.pages.success', compact('order'));
        }
        if ($order->status === 'decline') {
            return redirect()->route('checkout.index')
                ->with('error', 'PayPal confirmed that payment did not complete. Review your cart before trying again.');
        }
        abort_unless($order->status === 'pending' && !$order->payment_status, 404);

        try {
            $this->inventory->reserve($order);
        } catch (ValidationException $exception) {
            $this->inventory->declineBeforeCapture($order);

            return redirect()->route('checkout.index')
                ->with('error', $exception->errors()['cart'][0] ?? 'Your order is no longer available.');
        }

        try {
            $capture = $this->payPal->completePayment($order);
        } catch (ConnectionException|RequestException|UnexpectedValueException $exception) {
            Log::warning('PayPal capture is awaiting reconciliation.', [
                'order_id' => $order->id,
                'exception' => $exception::class,
            ]);

            return response()->view('site.pages.payment-pending', compact('order'), 202);
        }

        $order = $this->inventory->complete($order, $capture['capture_id']);
        $this->cart->clearItemsForOrder($order->id);

        return view('site.pages.success', compact('order'));
    }
}
