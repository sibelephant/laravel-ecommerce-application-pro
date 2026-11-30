<?php

namespace Tests\Unit;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Services\PayPalService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use UnexpectedValueException;

class PayPalServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'settings.paypal_client_id' => 'client-id',
            'settings.paypal_secret_id' => 'client-secret',
            'settings.currency_code' => 'GBP',
            'services.paypal.mode' => 'sandbox',
        ]);
    }

    public function test_it_creates_a_paypal_order_and_returns_its_approval_details(): void
    {
        Http::fake([
            'api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response(['access_token' => 'token']),
            'api-m.sandbox.paypal.com/v2/checkout/orders' => Http::response([
                'id' => 'PAYPAL-ORDER-1',
                'links' => [
                    ['rel' => 'payer-action', 'href' => 'https://www.sandbox.paypal.com/checkoutnow'],
                ],
            ], 201),
        ]);

        $result = app(PayPalService::class)->createOrder($this->orderWithItems());

        $this->assertSame([
            'id' => 'PAYPAL-ORDER-1',
            'approval_url' => 'https://www.sandbox.paypal.com/checkoutnow',
        ], $result);
        Http::assertSent(fn (Request $request) =>
            str_ends_with($request->url(), '/v2/checkout/orders')
            && $request->data()['purchase_units'][0]['amount']['value'] === '42.50'
            && $request->data()['purchase_units'][0]['invoice_id'] === 'ORD-1'
            && $request->data()['purchase_units'][0]['items'][0]['quantity'] === '2'
            && $request->data()['purchase_units'][0]['items'][0]['unit_amount']['value'] === '21.25'
            && $request->data()['payment_source']['paypal']['experience_context']['return_url'] === route('checkout.payment.complete')
        );
    }

    public function test_it_captures_the_stored_paypal_order_and_checks_amount_and_currency(): void
    {
        Http::fake([
            'api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response(['access_token' => 'token']),
            'api-m.sandbox.paypal.com/v2/checkout/orders/PAYPAL-ORDER-1/capture' => Http::response([
                'id' => 'PAYPAL-ORDER-1',
                'status' => 'COMPLETED',
                'purchase_units' => [[
                    'invoice_id' => 'ORD-1',
                    'payments' => [
                        'captures' => [[
                            'id' => 'CAPTURE-1',
                            'status' => 'COMPLETED',
                            'amount' => ['currency_code' => 'GBP', 'value' => '42.50'],
                        ]],
                    ],
                ]],
            ]),
        ]);

        $this->assertSame(
            ['capture_id' => 'CAPTURE-1'],
            app(PayPalService::class)->completePayment($this->orderWithItems())
        );
        Http::assertSent(fn (Request $request) =>
            str_ends_with($request->url(), '/v2/checkout/orders/PAYPAL-ORDER-1/capture')
            && $request->hasHeader('PayPal-Request-Id')
        );
    }

    public function test_it_rejects_a_capture_for_the_wrong_amount(): void
    {
        Http::fake([
            'api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response(['access_token' => 'token']),
            'api-m.sandbox.paypal.com/v2/checkout/orders/PAYPAL-ORDER-1/capture' => Http::response($this->capturePayload('42.51', 'GBP')),
        ]);

        $this->expectException(UnexpectedValueException::class);
        app(PayPalService::class)->completePayment($this->orderWithItems());
    }

    public function test_it_rejects_a_capture_in_the_wrong_currency(): void
    {
        Http::fake([
            'api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response(['access_token' => 'token']),
            'api-m.sandbox.paypal.com/v2/checkout/orders/PAYPAL-ORDER-1/capture' => Http::response($this->capturePayload('42.50', 'USD')),
        ]);

        $this->expectException(UnexpectedValueException::class);
        app(PayPalService::class)->completePayment($this->orderWithItems());
    }

    public function test_it_reports_a_declined_capture_when_reconciling_an_order(): void
    {
        Http::fake([
            'api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response(['access_token' => 'token']),
            'api-m.sandbox.paypal.com/v2/checkout/orders/PAYPAL-ORDER-1' => Http::response([
                'id' => 'PAYPAL-ORDER-1',
                'status' => 'COMPLETED',
                'purchase_units' => [[
                    'invoice_id' => 'ORD-1',
                    'payments' => [
                        'captures' => [[
                            'id' => 'CAPTURE-DECLINED',
                            'status' => 'DECLINED',
                            'amount' => ['currency_code' => 'GBP', 'value' => '42.50'],
                        ]],
                    ],
                ]],
            ]),
        ]);

        $this->assertSame(
            ['status' => 'DECLINED'],
            app(PayPalService::class)->inspectOrder($this->orderWithItems())
        );
    }

    public function test_it_validates_a_capture_from_a_webhook(): void
    {
        $order = $this->orderWithItems();
        $capture = [
            'id' => 'CAPTURE-WEBHOOK-1',
            'status' => 'COMPLETED',
            'invoice_id' => 'ORD-1',
            'supplementary_data' => [
                'related_ids' => ['order_id' => 'PAYPAL-ORDER-1'],
            ],
            'amount' => ['currency_code' => 'GBP', 'value' => '42.50'],
        ];

        $this->assertSame(
            ['capture_id' => 'CAPTURE-WEBHOOK-1'],
            app(PayPalService::class)->captureFromWebhook($order, $capture)
        );

        $capture['amount']['value'] = '42.51';
        $this->expectException(UnexpectedValueException::class);
        app(PayPalService::class)->captureFromWebhook($order, $capture);
    }

    private function orderWithItems(): Order
    {
        $order = new Order([
            'order_number' => 'ORD-1',
            'paypal_order_id' => 'PAYPAL-ORDER-1',
            'grand_total' => '42.50',
        ]);
        $order->setRelation('user', new User([
            'first_name' => 'Casey',
            'last_name' => 'Customer',
        ]));
        $item = new OrderItem([
            'quantity' => 2,
            'price' => '42.50',
        ]);
        $item->setRelation('product', new Product(['name' => 'Keyboard']));
        $order->setRelation('items', collect([$item]));

        return $order;
    }

    private function capturePayload(string $value, string $currency): array
    {
        return [
            'id' => 'PAYPAL-ORDER-1',
            'status' => 'COMPLETED',
            'purchase_units' => [[
                'invoice_id' => 'ORD-1',
                'payments' => [
                    'captures' => [[
                        'id' => 'CAPTURE-1',
                        'status' => 'COMPLETED',
                        'amount' => ['currency_code' => $currency, 'value' => $value],
                    ]],
                ],
            ]],
        ];
    }
}
