@extends('site.app')
@section('title', 'Payment Pending')
@section('content')
    <section class="section-pagetop bg-dark">
        <div class="container clearfix">
            <h2 class="title-page">Payment Pending</h2>
        </div>
    </section>
    <section class="section-content bg padding-y border-top">
        <div class="container">
            <div class="row">
                <main class="col-sm-12">
                    <p class="alert alert-warning">
                        PayPal is still confirming your payment for order {{ $order->order_number }}.
                        Your inventory is held while we check the result. Do not start another order.
                    </p>
                    <a class="btn btn-primary" href="{{ route('checkout.payment.complete', ['token' => $order->paypal_order_id]) }}">
                        Check payment again
                    </a>
                </main>
            </div>
        </div>
    </section>
@stop
