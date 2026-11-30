<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\OrderInventoryService;
use App\Services\PayPalService;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use UnexpectedValueException;

class ReconcilePayPalOrders extends Command
{
    protected $signature = 'paypal:reconcile-orders';

    protected $description = 'Reconcile reserved pending orders with PayPal';

    public function handle(PayPalService $payPal, OrderInventoryService $inventory): int
    {
        Order::query()
            ->where('status', 'pending')
            ->where('inventory_status', 'reserved')
            ->whereNotNull('paypal_order_id')
            ->orderBy('id')
            ->chunkById(100, function ($orders) use ($payPal, $inventory): void {
                foreach ($orders as $order) {
                    try {
                        $providerOrder = $payPal->inspectOrder($order);

                        if ($providerOrder['status'] === 'COMPLETED') {
                            $inventory->complete($order, $providerOrder['capture_id']);
                        } elseif (in_array($providerOrder['status'], ['VOIDED', 'DECLINED'], true)) {
                            $inventory->releaseAfterConfirmedFailure($order);
                        }
                    } catch (ConnectionException|RequestException|UnexpectedValueException $exception) {
                        Log::warning('PayPal order reconciliation failed.', [
                            'order_id' => $order->id,
                            'exception' => $exception::class,
                        ]);
                    }
                }
            });

        return self::SUCCESS;
    }
}
