<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductAttribute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class OrderInventoryService
{
    public function reserve(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            $lockedOrder = Order::lockForUpdate()->findOrFail($order->id);

            if (in_array($lockedOrder->inventory_status, ['reserved', 'committed'], true)) {
                return;
            }

            if ($lockedOrder->status !== 'pending' || $lockedOrder->payment_status) {
                throw ValidationException::withMessages([
                    'cart' => 'This order is no longer available for payment.',
                ]);
            }

            [$productQuantities, $optionQuantities, $optionProducts] = $this->quantitiesFor($lockedOrder);
            $products = Product::whereIn('id', array_keys($productQuantities))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $options = ProductAttribute::whereIn('id', array_keys($optionQuantities))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($productQuantities as $productId => $quantity) {
                $product = $products->get($productId);
                if (!$product || !$product->status || (int) $product->quantity < $quantity) {
                    throw ValidationException::withMessages([
                        'cart' => 'A product in your order is no longer available in that quantity.',
                    ]);
                }
            }

            foreach ($optionQuantities as $optionId => $quantity) {
                $option = $options->get($optionId);
                if (!$option
                    || (int) $option->product_id !== $optionProducts[$optionId]
                    || (int) $option->quantity < $quantity) {
                    throw ValidationException::withMessages([
                        'cart' => 'A product option in your order is no longer available.',
                    ]);
                }
            }

            foreach ($productQuantities as $productId => $quantity) {
                $products->get($productId)->decrement('quantity', $quantity);
            }

            foreach ($optionQuantities as $optionId => $quantity) {
                $options->get($optionId)->decrement('quantity', $quantity);
            }

            $lockedOrder->inventory_status = 'reserved';
            $lockedOrder->save();

            Log::info('Inventory reserved for PayPal capture.', [
                'order_id' => $lockedOrder->id,
                'products' => $productQuantities,
                'options' => $optionQuantities,
            ]);
        });
    }

    public function complete(Order $order, string $captureId): Order
    {
        return DB::transaction(function () use ($order, $captureId): Order {
            $lockedOrder = Order::lockForUpdate()->findOrFail($order->id);

            if ($lockedOrder->payment_status && $lockedOrder->status === 'processing') {
                return $lockedOrder;
            }

            if ($lockedOrder->status !== 'pending'
                || $lockedOrder->inventory_status !== 'reserved'
                || $lockedOrder->payment_status) {
                throw new RuntimeException('The order is not in a state that can be completed.');
            }

            $lockedOrder->status = 'processing';
            $lockedOrder->payment_status = true;
            $lockedOrder->payment_method = 'PayPal - '.$captureId;
            $lockedOrder->inventory_status = 'committed';
            $lockedOrder->save();

            Log::info('PayPal payment completed for order.', [
                'order_id' => $lockedOrder->id,
                'capture_id' => $captureId,
            ]);

            return $lockedOrder;
        });
    }

    public function declineBeforeCapture(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            $lockedOrder = Order::lockForUpdate()->findOrFail($order->id);

            if ($lockedOrder->payment_status || $lockedOrder->inventory_status !== 'not_reserved') {
                return;
            }

            $lockedOrder->status = 'decline';
            $lockedOrder->save();
        });
    }

    public function releaseAfterConfirmedFailure(Order $order): bool
    {
        return DB::transaction(function () use ($order): bool {
            $lockedOrder = Order::lockForUpdate()->findOrFail($order->id);

            if ($lockedOrder->payment_status) {
                return false;
            }

            if ($lockedOrder->inventory_status === 'released') {
                return true;
            }

            if ($lockedOrder->status !== 'pending') {
                return false;
            }

            if ($lockedOrder->inventory_status === 'reserved') {
                [$productQuantities, $optionQuantities, $optionProducts] = $this->quantitiesFor($lockedOrder);
                $products = Product::whereIn('id', array_keys($productQuantities))
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');
                $options = ProductAttribute::whereIn('id', array_keys($optionQuantities))
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                if ($products->count() !== count($productQuantities)
                    || $options->count() !== count($optionQuantities)) {
                    throw new RuntimeException('Cannot release inventory because a reserved item no longer exists.');
                }
                foreach ($optionProducts as $optionId => $productId) {
                    if ((int) $options->get($optionId)->product_id !== $productId) {
                        throw new RuntimeException('Cannot release inventory because a reserved option changed products.');
                    }
                }

                foreach ($productQuantities as $productId => $quantity) {
                    $products->get($productId)->increment('quantity', $quantity);
                }

                foreach ($optionQuantities as $optionId => $quantity) {
                    $options->get($optionId)->increment('quantity', $quantity);
                }
            }

            $lockedOrder->status = 'decline';
            $lockedOrder->inventory_status = 'released';
            $lockedOrder->save();

            Log::info('Inventory released after confirmed PayPal payment failure.', [
                'order_id' => $lockedOrder->id,
            ]);

            return true;
        });
    }

    private function quantitiesFor(Order $order): array
    {
        $products = [];
        $options = [];
        $optionProducts = [];

        foreach ($order->items as $item) {
            $quantity = (int) $item->quantity;
            if ($quantity < 1) {
                throw ValidationException::withMessages([
                    'cart' => 'An order item has an invalid quantity.',
                ]);
            }

            $productId = (int) $item->product_id;
            $products[$productId] = ($products[$productId] ?? 0) + $quantity;

            foreach ($item->attribute_ids ?? [] as $optionId) {
                $optionId = (int) $optionId;
                if ($optionId < 1) {
                    throw ValidationException::withMessages([
                        'cart' => 'An order contains an invalid product option.',
                    ]);
                }

                $options[$optionId] = ($options[$optionId] ?? 0) + $quantity;
                $optionProducts[$optionId] = $productId;
                if (count(array_filter($item->attribute_ids, fn ($id) => (int) $id === $optionId)) !== 1) {
                    throw ValidationException::withMessages([
                        'cart' => 'An order contains a duplicate product option.',
                    ]);
                }
            }
        }

        if ($products === []) {
            throw ValidationException::withMessages([
                'cart' => 'The order has no items to reserve.',
            ]);
        }

        return [$products, $options, $optionProducts];
    }
}
