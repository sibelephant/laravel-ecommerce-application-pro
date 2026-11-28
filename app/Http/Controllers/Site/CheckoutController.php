<?php

namespace App\Http\Controllers\Site;

use App\Models\Order;
use Illuminate\Http\Request;
use App\Services\PayPalService;
use App\Contracts\OrderContract;
use App\Http\Controllers\Controller;
use App\Services\CartService;
use App\Http\Requests\PlaceOrderRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class CheckoutController extends Controller
{
    protected $payPal;

    protected $orderRepository;

    protected $cart;

    public function __construct(OrderContract $orderRepository, PayPalService $payPal, CartService $cart)
    {
        $this->payPal = $payPal;
        $this->orderRepository = $orderRepository;
        $this->cart = $cart;
    }

    public function getCheckout()
    {
        if ($this->cart->isEmpty()) {
            return redirect()->route('checkout.cart')->with('error', 'Your shopping cart is empty.');
        }

        try {
            $cartTotal = $this->orderRepository->quoteCart();
        } catch (ValidationException $exception) {
            return redirect()->route('checkout.cart')
                ->with('error', $exception->errors()['cart'][0] ?? 'Your cart is no longer available.');
        }

        return view('site.pages.checkout', compact('cartTotal'));
    }

    public function placeOrder(PlaceOrderRequest $request)
    {
        if ($this->cart->isEmpty()) {
            return redirect()->route('checkout.cart')->with('error', 'Your shopping cart is empty.');
        }

        $order = $this->orderRepository->storeOrderDetails($request->validated(), (int) $request->user()->id);

        try {
            $payment = $this->payPal->createOrder($order);
        } catch (Throwable) {
            $order->status = 'decline';
            $order->save();

            return redirect()->route('checkout.index')
                ->with('error', 'We could not start your payment. Please try again.');
        }

        $order->paypal_order_id = $payment['id'];
        $order->save();
        $this->cart->rememberOrderItems(
            $order->id,
            $this->cart->getContent()->pluck('id')->all()
        );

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
            return view('site.pages.success', compact('order'));
        }
        abort_unless($order->status === 'pending' && !$order->payment_status, 404);

        try {
            $capture = $this->payPal->completePayment($order);
        } catch (Throwable) {
            return redirect()->route('checkout.index')
                ->with('error', 'PayPal could not confirm your payment. Please contact support if you were charged.');
        }

        $paymentCompletedNow = false;
        $order = DB::transaction(function () use ($order, $capture, $token, $request, &$paymentCompletedNow) {
            $lockedOrder = Order::lockForUpdate()->findOrFail($order->id);
            if ((int) $lockedOrder->user_id !== (int) $request->user()->id
                || $lockedOrder->paypal_order_id !== $token) {
                return null;
            }
            if ($lockedOrder->status === 'processing' && $lockedOrder->payment_status) {
                return $lockedOrder;
            }
            if ($lockedOrder->status !== 'pending' || $lockedOrder->payment_status) {
                return null;
            }

            $lockedOrder->status = 'processing';
            $lockedOrder->payment_status = true;
            $lockedOrder->payment_method = 'PayPal - '.$capture['capture_id'];
            $lockedOrder->save();
            $paymentCompletedNow = true;

            return $lockedOrder;
        });

        if (!$order) {
            return redirect()->route('checkout.index')
                ->with('error', 'This order is no longer pending.');
        }

        if ($paymentCompletedNow) {
            $this->cart->clearItemsForOrder($order->id);
        }
        return view('site.pages.success', compact('order'));
    }
}
