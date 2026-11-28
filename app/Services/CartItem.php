<?php

namespace App\Services;

class CartItem
{
    public function __construct(
        public string $id,
        public int $productId,
        public string $name,
        public float $price,
        public int $quantity,
        public array $attributes = [],
        public array $attributeIds = []
    ) {
    }

    public function getPriceSum(): float
    {
        return $this->price * $this->quantity;
    }
}
