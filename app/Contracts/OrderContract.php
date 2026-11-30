<?php

namespace App\Contracts;

interface OrderContract
{
    public function storeOrderDetails(array $params, int $userId, string $checkoutKey);

    public function quoteCart(): string;

    public function listOrders(string $order = 'id', string $sort = 'desc', array $columns = ['*']);

    public function findOrderByNumber($orderNumber);
}
