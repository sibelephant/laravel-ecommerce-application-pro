<?php

namespace App\Repositories;

use App\Models\Order;
use App\Models\Product;
use App\Contracts\OrderContract;
use App\Services\CartService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrderRepository extends BaseRepository implements OrderContract
{
    public function __construct(Order $model, private CartService $cart)
    {
        parent::__construct($model);
        $this->model = $model;
    }

    public function storeOrderDetails(array $params, int $userId, string $checkoutKey)
    {
        return DB::transaction(function () use ($params, $userId, $checkoutKey) {
            $quote = $this->buildCartQuote(true);
            $displayedSignature = $this->cart->getQuoteSignature();

            if ($displayedSignature !== null && !hash_equals($displayedSignature, $quote['signature'])) {
                $this->cart->rememberQuote($quote['signature']);
                throw ValidationException::withMessages([
                    'cart' => 'Prices or items changed. Review the updated order total before placing your order.',
                ]);
            }

            $existingOrder = Order::where('checkout_key', $checkoutKey)->lockForUpdate()->first();
            $payloadHash = hash('sha256', json_encode($params, JSON_THROW_ON_ERROR));
            if ($existingOrder) {
                if ((int) $existingOrder->user_id !== $userId
                    || $existingOrder->checkout_signature !== $quote['signature']
                    || $existingOrder->checkout_payload_hash !== $payloadHash
                    || $existingOrder->status !== 'pending') {
                    throw ValidationException::withMessages([
                        'checkout_key' => 'This checkout attempt has changed. Review your order and try again.',
                    ]);
                }

                return $existingOrder->load('user', 'items.product');
            }

            $order = Order::create([
                'order_number' => 'ORD-'.strtoupper((string) Str::uuid()),
                'checkout_key' => $checkoutKey,
                'checkout_signature' => $quote['signature'],
                'checkout_payload_hash' => $payloadHash,
                'inventory_status' => 'not_reserved',
                'user_id' => $userId,
                'status' => 'pending',
                'grand_total' => $quote['total'],
                'item_count' => $quote['item_count'],
                'payment_status' => false,
                'payment_method' => null,
                'first_name' => $params['first_name'],
                'last_name' => $params['last_name'],
                'address' => $params['address'],
                'city' => $params['city'],
                'country' => $params['country'],
                'post_code' => $params['post_code'],
                'phone_number' => $params['phone_number'],
                'notes' => $params['notes'] ?? null,
            ]);

            $order->items()->createMany($quote['items']);

            return $order->load('user', 'items.product');
        });
    }

    public function quoteCart(): string
    {
        $quote = $this->buildCartQuote(false);
        $this->cart->rememberQuote($quote['signature']);

        return $quote['total'];
    }

    private function buildCartQuote(bool $lockProducts): array
    {
        $items = $this->cart->getContent();
        if ($items->isEmpty()) {
            throw ValidationException::withMessages([
                'cart' => 'Your shopping cart is empty.',
            ]);
        }

        $quantities = [];
        $optionQuantities = [];
        foreach ($items as $item) {
            $quantities[$item->productId] = ($quantities[$item->productId] ?? 0) + $item->quantity;
            foreach ($item->attributeIds as $selectedId) {
                $optionId = (int) $selectedId;
                $optionQuantities[$optionId] = ($optionQuantities[$optionId] ?? 0) + $item->quantity;
            }
        }

        $query = Product::with('attributes.attribute')->whereIn('id', array_keys($quantities));
        if ($lockProducts) {
            $query->lockForUpdate();
        }
        $products = $query->get()->keyBy('id');
        $orderItems = [];
        $quoteRows = [];
        $totalCents = 0;

        foreach ($items as $item) {
            if ($item->quantity < 1) {
                throw ValidationException::withMessages([
                    'cart' => 'A product in your cart has an invalid quantity.',
                ]);
            }

            $product = $products->get($item->productId);
            if (!$product || !$product->status || $quantities[$item->productId] > $product->quantity) {
                throw ValidationException::withMessages([
                    'cart' => 'A product in your cart is no longer available in the requested quantity.',
                ]);
            }

            $availableAttributes = $product->attributes->keyBy('id');
            $selectedAttributeIds = [];
            $optionPrice = 0;
            foreach ($product->attributes->groupBy('attribute_id') as $attributeId => $choices) {
                $selectedId = $item->attributeIds[$attributeId] ?? null;
                $choice = $selectedId ? $availableAttributes->get($selectedId) : null;

                if (!$choice || (int) $choice->attribute_id !== (int) $attributeId
                    || ($optionQuantities[(int) $choice->id] ?? 0) > (int) $choice->quantity) {
                    throw ValidationException::withMessages([
                        'cart' => 'A selected product option is no longer available.',
                    ]);
                }

                $selectedAttributeIds[] = (int) $choice->id;
                $optionPrice += (float) ($choice->price ?? 0);
            }

            if (count($selectedAttributeIds) !== count($item->attributeIds)) {
                throw ValidationException::withMessages([
                    'cart' => 'A selected product option is no longer available.',
                ]);
            }

            $basePrice = $product->sale_price > 0 ? $product->sale_price : $product->price;
            if (!is_numeric($basePrice)) {
                throw ValidationException::withMessages([
                    'cart' => 'A product in your cart no longer has a valid price.',
                ]);
            }

            $unitCents = (int) round(((float) $basePrice + $optionPrice) * 100);
            $lineCents = $unitCents * $item->quantity;
            $totalCents += $lineCents;
            $orderItems[] = [
                'product_id' => $product->id,
                'quantity' => $item->quantity,
                'price' => number_format($lineCents / 100, 2, '.', ''),
                'attribute_ids' => $selectedAttributeIds,
            ];
            $quoteRows[] = [
                $item->id,
                $product->id,
                $item->quantity,
                $selectedAttributeIds,
                $unitCents,
            ];
        }

        return [
            'total' => number_format($totalCents / 100, 2, '.', ''),
            'item_count' => array_sum($quantities),
            'items' => $orderItems,
            'signature' => hash('sha256', json_encode($quoteRows, JSON_THROW_ON_ERROR)),
        ];
    }

    public function listOrders(string $order = 'id', string $sort = 'desc', array $columns = ['*'])
    {
        return $this->all($columns, $order, $sort);
    }

    public function findOrderByNumber($orderNumber)
    {
        return Order::where('order_number', $orderNumber)->first();
    }
}
