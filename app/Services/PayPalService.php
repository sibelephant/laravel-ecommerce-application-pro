<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use UnexpectedValueException;

class PayPalService
{
    private ?string $accessToken = null;

    private int $accessTokenExpiresAt = 0;

    public function createOrder(Order $order): array
    {
        $response = $this->api()
            ->withHeader('PayPal-Request-Id', $this->requestId('create', $order->order_number))
            ->withHeader('Prefer', 'return=representation')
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

        $response = $this->api()
            ->withHeader('PayPal-Request-Id', $this->requestId('capture', $orderId))
            ->withHeader('Prefer', 'return=representation')
            ->post('/v2/checkout/orders/'.rawurlencode($orderId).'/capture', [])
            ->throw()
            ->json();

        return $this->captureDetails($order, $response);
    }

    public function inspectOrder(Order $order): array
    {
        $orderId = $order->paypal_order_id;
        if (!is_string($orderId) || $orderId === '') {
            throw new UnexpectedValueException('The order has no PayPal order ID.');
        }

        $response = $this->api()
            ->get('/v2/checkout/orders/'.rawurlencode($orderId))
            ->throw()
            ->json();

        $purchaseUnit = $response['purchase_units'][0] ?? [];
        if (($response['id'] ?? null) !== $orderId
            || ($purchaseUnit['invoice_id'] ?? null) !== $order->order_number) {
            throw new UnexpectedValueException('PayPal returned a different order.');
        }

        $status = $response['status'] ?? null;
        $captureStatus = $purchaseUnit['payments']['captures'][0]['status'] ?? null;
        if ($captureStatus === 'DECLINED') {
            return ['status' => 'DECLINED'];
        }

        if ($status === 'COMPLETED') {
            return ['status' => $status] + $this->captureDetails($order, $response);
        }

        return ['status' => $status];
    }

    public function verifyWebhookSignature(array $headers, array $event): bool
    {
        $webhookId = config('services.paypal.webhook_id');
        if (!is_string($webhookId) || $webhookId === '') {
            throw new RuntimeException('The PayPal webhook ID is not configured.');
        }

        $values = [
            'auth_algo' => $headers['auth_algo'] ?? null,
            'cert_url' => $headers['cert_url'] ?? null,
            'transmission_id' => $headers['transmission_id'] ?? null,
            'transmission_sig' => $headers['transmission_sig'] ?? null,
            'transmission_time' => $headers['transmission_time'] ?? null,
        ];
        foreach ($values as $value) {
            if (!is_string($value) || $value === '') {
                return false;
            }
        }

        $response = $this->api()
            ->post('/v1/notifications/verify-webhook-signature', [
                ...$values,
                'webhook_id' => $webhookId,
                'webhook_event' => $event,
            ])
            ->throw()
            ->json();

        return ($response['verification_status'] ?? null) === 'SUCCESS';
    }

    public function captureFromWebhook(Order $order, array $capture): array
    {
        $relatedOrderId = $capture['supplementary_data']['related_ids']['order_id'] ?? null;
        if ($relatedOrderId !== $order->paypal_order_id
            || ($capture['status'] ?? null) !== 'COMPLETED'
            || ($capture['invoice_id'] ?? null) !== $order->order_number
            || !is_string($capture['id'] ?? null)
            || $capture['id'] === '') {
            throw new UnexpectedValueException('PayPal webhook does not match the stored order.');
        }

        $this->validateCaptureAmount($order, $capture['amount'] ?? []);

        return ['capture_id' => $capture['id']];
    }

    private function captureDetails(Order $order, array $response): array
    {
        $orderId = $order->paypal_order_id;
        $purchaseUnit = $response['purchase_units'][0] ?? [];
        $capture = $purchaseUnit['payments']['captures'][0] ?? [];

        if (($response['id'] ?? null) !== $orderId
            || ($response['status'] ?? null) !== 'COMPLETED'
            || ($capture['status'] ?? null) !== 'COMPLETED'
            || ($purchaseUnit['invoice_id'] ?? null) !== $order->order_number
            || !is_string($capture['id'] ?? null)
            || $capture['id'] === '') {
            throw new UnexpectedValueException('PayPal did not confirm the expected order capture.');
        }

        $this->validateCaptureAmount($order, $capture['amount'] ?? []);

        return ['capture_id' => $capture['id']];
    }

    private function validateCaptureAmount(Order $order, array $amount): void
    {
        $expectedCents = $this->toCents($order->grand_total);
        $actualCents = $this->toCents($amount['value'] ?? null);
        $currency = strtoupper((string) config('settings.currency_code'));

        if ($expectedCents === null
            || $actualCents !== $expectedCents
            || strtoupper((string) ($amount['currency_code'] ?? '')) !== $currency) {
            throw new UnexpectedValueException('PayPal capture amount or currency does not match the order.');
        }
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

        if ($this->accessToken === null || time() >= $this->accessTokenExpiresAt) {
            $tokenResponse = Http::asForm()
                ->withBasicAuth($clientId, $secret)
                ->timeout(15)
                ->post($baseUrl.'/v1/oauth2/token', ['grant_type' => 'client_credentials'])
                ->throw()
                ->json();
            $token = $tokenResponse['access_token'] ?? null;

            if (!is_string($token) || $token === '') {
                throw new UnexpectedValueException('PayPal did not return an access token.');
            }

            $this->accessToken = $token;
            $this->accessTokenExpiresAt = time() + max(60, (int) ($tokenResponse['expires_in'] ?? 300) - 60);
        }

        return Http::baseUrl($baseUrl)
            ->acceptJson()
            ->withToken($this->accessToken)
            ->timeout(15);
    }

    private function requestId(string $action, string $key): string
    {
        return substr(hash('sha256', $action.':'.$key), 0, 36);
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
