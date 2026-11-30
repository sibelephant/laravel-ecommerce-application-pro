<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\OrderInventoryService;
use App\Services\PayPalService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use UnexpectedValueException;

class PaymentWebhookController extends Controller
{
    public function __invoke(Request $request, PayPalService $payPal, OrderInventoryService $inventory)
    {
        $event = $request->all();
        $eventId = $event['id'] ?? null;
        $eventType = $event['event_type'] ?? null;

        if (!is_string($eventId) || $eventId === ''
            || !is_string($eventType) || $eventType === '') {
            return response()->json(['message' => 'Invalid webhook event.'], 400);
        }

        try {
            $verified = $payPal->verifyWebhookSignature([
                'auth_algo' => $request->header('PAYPAL-AUTH-ALGO'),
                'cert_url' => $request->header('PAYPAL-CERT-URL'),
                'transmission_id' => $request->header('PAYPAL-TRANSMISSION-ID'),
                'transmission_sig' => $request->header('PAYPAL-TRANSMISSION-SIG'),
                'transmission_time' => $request->header('PAYPAL-TRANSMISSION-TIME'),
            ], $event);
        } catch (ConnectionException|RequestException $exception) {
            Log::warning('PayPal webhook signature verification failed to reach PayPal.', [
                'event_id' => $eventId,
                'exception' => $exception::class,
            ]);

            return response()->json(['message' => 'Webhook verification is temporarily unavailable.'], 503);
        }

        if (!$verified) {
            Log::warning('Rejected invalid PayPal webhook signature.', ['event_id' => $eventId]);

            return response()->json(['message' => 'Invalid webhook signature.'], 400);
        }

        if ($eventType !== 'PAYMENT.CAPTURE.COMPLETED') {
            return response()->noContent();
        }

        $capture = $event['resource'] ?? null;
        if (!is_array($capture)) {
            return response()->json(['message' => 'Webhook capture data is incomplete.'], 400);
        }
        $paypalOrderId = $capture['supplementary_data']['related_ids']['order_id'] ?? null;
        if (!is_string($paypalOrderId) || $paypalOrderId === '') {
            return response()->json(['message' => 'Webhook capture data is incomplete.'], 400);
        }

        $order = Order::where('paypal_order_id', $paypalOrderId)->first();
        if (!$order) {
            Log::warning('Received PayPal capture for an unknown order.', [
                'event_id' => $eventId,
                'paypal_order_id' => $paypalOrderId,
            ]);

            return response()->noContent();
        }

        try {
            $verifiedCapture = $payPal->captureFromWebhook($order, $capture);
            DB::transaction(function () use ($eventId, $eventType, $paypalOrderId, $order, $verifiedCapture, $inventory): void {
                $inserted = DB::table('paypal_webhook_events')->insertOrIgnore([
                    'event_id' => $eventId,
                    'event_type' => $eventType,
                    'paypal_order_id' => $paypalOrderId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                if ($inserted === 0) {
                    return;
                }

                $inventory->complete($order, $verifiedCapture['capture_id']);
            });
        } catch (UnexpectedValueException) {
            Log::warning('Rejected PayPal capture webhook that did not match the order.', [
                'event_id' => $eventId,
                'order_id' => $order->id,
            ]);

            return response()->json(['message' => 'Webhook capture does not match the order.'], 422);
        } catch (QueryException $exception) {
            Log::warning('PayPal capture webhook could not be stored.', [
                'event_id' => $eventId,
                'order_id' => $order->id,
                'exception' => $exception::class,
            ]);

            return response()->json(['message' => 'Webhook processing failed.'], 503);
        }

        return response()->noContent();
    }
}
