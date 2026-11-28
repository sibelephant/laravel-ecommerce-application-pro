<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use UnexpectedValueException;

class PayPalService
{
    public function createOrder(Order $order): array
    {
        $response = $this->api()->withHeader('Prefer', 'return=representation')
            ->post('/v2/checkout/orders', [
                'intent' => 'CAPTURE',
                'purchase_units' => [$this->purchaseUnit($order)],
                'payment_source' => [
                    'paypal' => [
                        'experience_context' => [
                            'return_url' => route('checkout.payment.complete'),
                            'cancel_url' => route('checkout.index'),
                        ],
                    ],
                ],
            ])->throw()->json();

        $orderId = $response['id'] ?? null;
        $approvalUrl = collect($response['links'] ?? [])
            ->first(fn ($link) => is_array($link) && in_array($link['rel'] ?? null, ['approve', 'payer-action'], true))['href'] ?? null;
        $approvalHost = is_string($approvalUrl)
            ? strtolower((string) parse_url($approvalUrl, PHP_URL_HOST))
            : null;

        if (!is_string($orderId) || $orderId === ''
            || !is_string($approvalUrl)
            || parse_url($approvalUrl, PHP_URL_SCHEME) !== 'https'
            || !in_array($approvalHost, ['www.paypal.com', 'www.sandbox.paypal.com'], true)) {
            throw new UnexpectedValueException('PayPal did not return a valid order approval link.');
        }

        return [
            'id' => $orderId,
            'approval_url' => $approvalUrl,
        ];
    }

    public function completePayment(Order $order): array
    {
        $orderId = $order->paypal_order_id;
        if (!is_string($orderId) || $orderId === '') {
            throw new UnexpectedValueException('The order has no PayPal order ID.');
        }

        $requestId = substr(hash('sha256', 'capture:'.$orderId), 0, 36);
        $response = $this->api()
            ->withHeader('PayPal-Request-Id', $requestId)
            ->withHeader('Prefer', 'return=representation')
            ->post('/v2/checkout/orders/'.rawurlencode($orderId).'/capture', [])
            ->throw()
            ->json();

        $purchaseUnit = $response['purchase_units'][0] ?? [];
        $capture = $purchaseUnit['payments']['captures'][0] ?? [];
        $capturedAmount = $capture['amount'] ?? [];
        $expectedCents = $this->toCents($order->grand_total);
        $actualCents = $this->toCents($capturedAmount['value'] ?? null);
        $currency = strtoupper((string) config('settings.currency_code'));

        if (($response['id'] ?? null) !== $orderId
            || ($response['status'] ?? null) !== 'COMPLETED'
            || ($capture['status'] ?? null) !== 'COMPLETED'
            || ($purchaseUnit['invoice_id'] ?? null) !== $order->order_number
            || !is_string($capture['id'] ?? null)
            || $capture['id'] === ''
            || $expectedCents === null
            || $actualCents !== $expectedCents
            || strtoupper((string) ($capturedAmount['currency_code'] ?? '')) !== $currency) {
            throw new UnexpectedValueException('PayPal did not confirm the expected order capture.');
        }

        return ['capture_id' => $capture['id']];
    }

    private function purchaseUnit(Order $order): array
    {
        $order->loadMissing('user', 'items.product');
        $currency = config('settings.currency_code');
        $totalCents = $this->toCents($order->grand_total);
        if ($totalCents === null) {
            throw new UnexpectedValueException('The order total is invalid.');
        }

        $purchaseUnit = [
            'reference_id' => $order->order_number,
            'invoice_id' => $order->order_number,
            'description' => $order->user->full_name,
            'amount' => [
                'currency_code' => $currency,
                'value' => $this->formatCents($totalCents),
            ],
        ];

        $items = $order->items
            ->filter(fn ($item) => (int) $item->quantity > 0)
            ->map(function ($item) use ($currency) {
                $quantity = (int) $item->quantity;
                $lineTotalCents = $this->toCents($item->price);
                if ($lineTotalCents === null) {
                    throw new UnexpectedValueException('An order item total is invalid.');
                }

                return [
                    'name' => $item->product->name,
                    'quantity' => (string) $quantity,
                    'unit_amount' => [
                        'currency_code' => $currency,
                        'value' => $this->formatCents((int) round($lineTotalCents / $quantity)),
                    ],
                ];
            });
        $itemsTotalCents = $items->sum(
            fn (array $item) => (int) round((float) $item['unit_amount']['value'] * 100) * (int) $item['quantity']
        );

        if ($items->isNotEmpty() && $itemsTotalCents === $totalCents) {
            $purchaseUnit['items'] = $items->values()->all();
            $purchaseUnit['amount']['breakdown'] = [
                'item_total' => [
                    'currency_code' => $currency,
                    'value' => $this->formatCents($itemsTotalCents),
                ],
            ];
        }

        return $purchaseUnit;
    }

    private function api(): PendingRequest
    {
        $clientId = config('settings.paypal_client_id');
        $secret = config('settings.paypal_secret_id');

        if (!is_string($clientId) || $clientId === '' || !is_string($secret) || $secret === '') {
            throw new RuntimeException('PayPal credentials are not configured.');
        }

        $baseUrl = config('services.paypal.mode') === 'live'
            ? 'https://api-m.paypal.com'
            : 'https://api-m.sandbox.paypal.com';

        $token = Http::asForm()
            ->withBasicAuth($clientId, $secret)
            ->timeout(15)
            ->post($baseUrl.'/v1/oauth2/token', ['grant_type' => 'client_credentials'])
            ->throw()
            ->json('access_token');

        if (!is_string($token) || $token === '') {
            throw new UnexpectedValueException('PayPal did not return an access token.');
        }

        return Http::baseUrl($baseUrl)
            ->acceptJson()
            ->withToken($token)
            ->timeout(15);
    }

    private function toCents(mixed $amount): ?int
    {
        return is_numeric($amount) ? (int) round((float) $amount * 100) : null;
    }

    private function formatCents(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
