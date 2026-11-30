<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class CartService
{
    private const SESSION_KEY = 'cart.items';
    private const ORDER_ITEMS_KEY = 'cart.order_items';
    private const QUOTE_KEY = 'cart.quote_signature';
    private const CHECKOUT_KEY = 'cart.checkout_key';
    private const CHECKOUT_SIGNATURE_KEY = 'cart.checkout_signature';

    public function add(
        string $id,
        int $productId,
        string $name,
        float $price,
        int $quantity,
        array $attributes = [],
        array $attributeIds = []
    ): void {
        $items = session(self::SESSION_KEY, []);
        $items[$id] = [
            'id' => $id,
            'product_id' => $productId,
            'name' => $name,
            'price' => $price,
            'quantity' => $quantity,
            'attributes' => $attributes,
            'attribute_ids' => $attributeIds,
        ];

        session([self::SESSION_KEY => $items]);
    }

    public function remove(string $id): void
    {
        $items = session(self::SESSION_KEY, []);
        unset($items[$id]);

        session([self::SESSION_KEY => $items]);
    }

    public function clear(): void
    {
        session()->forget(self::SESSION_KEY);
        $this->clearQuote();
        $this->clearCheckoutKey();
    }

    public function rememberQuote(string $signature): void
    {
        session([self::QUOTE_KEY => $signature]);
    }

    public function getQuoteSignature(): ?string
    {
        return session(self::QUOTE_KEY);
    }

    public function clearQuote(): void
    {
        session()->forget(self::QUOTE_KEY);
    }

    public function checkoutKeyFor(string $signature): string
    {
        $key = session(self::CHECKOUT_KEY);
        $currentSignature = session(self::CHECKOUT_SIGNATURE_KEY);

        if (!is_string($key) || !is_string($currentSignature) || !hash_equals($currentSignature, $signature)) {
            $key = (string) Str::uuid();
            session([
                self::CHECKOUT_KEY => $key,
                self::CHECKOUT_SIGNATURE_KEY => $signature,
            ]);
        }

        return $key;
    }

    public function hasCheckoutKey(string $key): bool
    {
        $sessionKey = session(self::CHECKOUT_KEY);

        return is_string($sessionKey) && hash_equals($sessionKey, $key);
    }

    public function currentCheckoutKey(): ?string
    {
        $key = session(self::CHECKOUT_KEY);

        return is_string($key) ? $key : null;
    }

    public function clearCheckoutKey(): void
    {
        session()->forget([self::CHECKOUT_KEY, self::CHECKOUT_SIGNATURE_KEY]);
    }

    public function rememberOrderItems(int|string $orderId, array $itemIds): void
    {
        $orders = session(self::ORDER_ITEMS_KEY, []);
        $orders[(string) $orderId] = array_map('strval', $itemIds);

        session([self::ORDER_ITEMS_KEY => $orders]);
    }

    public function clearItemsForOrder(int|string $orderId): void
    {
        $orders = session(self::ORDER_ITEMS_KEY, []);
        $itemIds = $orders[(string) $orderId] ?? [];
        $items = session(self::SESSION_KEY, []);

        foreach ($itemIds as $itemId) {
            unset($items[$itemId]);
        }

        if ($items === []) {
            session()->forget(self::SESSION_KEY);
        } else {
            session([self::SESSION_KEY => $items]);
        }

        unset($orders[(string) $orderId]);
        $this->clearQuote();
        $this->clearCheckoutKey();
        if ($orders === []) {
            session()->forget(self::ORDER_ITEMS_KEY);
        } else {
            session([self::ORDER_ITEMS_KEY => $orders]);
        }
    }

    public function isEmpty(): bool
    {
        return $this->getContent()->isEmpty();
    }

    public function getContent(): Collection
    {
        return collect(session(self::SESSION_KEY, []))
            ->filter(fn ($item) => is_array($item) && isset($item['product_id']))
            ->map(fn (array $item) => new CartItem(
                (string) $item['id'],
                (int) $item['product_id'],
                (string) $item['name'],
                (float) $item['price'],
                (int) $item['quantity'],
                $item['attributes'] ?? [],
                $item['attribute_ids'] ?? []
            ));
    }

    public function getSubTotal(): float
    {
        $cents = $this->getContent()->sum(
            fn (CartItem $item) => (int) round($item->price * 100) * $item->quantity
        );

        return $cents / 100;
    }

    public function getTotalQuantity(): int
    {
        return $this->getContent()->sum('quantity');
    }
}
