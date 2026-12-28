<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Razorpay\Api\Api;

class RazorpayPaymentController extends Controller
{
    /**
     * Razorpay payment statuses that represent authorized or captured funds.
     */
    private const PAID_STATUSES = ['captured', 'authorized'];

    /**
     * Check whether live or test Razorpay API credentials are configured.
     */
    public static function hasCredentials(): bool
    {
        return ! empty(config('services.razorpay.key_id'))
            && ! empty(config('services.razorpay.key_secret'));
    }

    /**
     * Determine whether configured Razorpay credentials are for live mode.
     */
    public static function isLiveMode(): bool
    {
        return str_starts_with((string) config('services.razorpay.key_id', ''), 'rzp_live_');
    }

    /**
     * Create a Razorpay order server-side for the specified INR amount in paise.
     *
     * @param  array<string, string>  $notes
     * @return array{id: string, amount: int, currency: string}
     */
    public static function createOrder(string $incrementId, int $amountPaise, array $notes = []): array
    {
        $api = self::makeApi();

        $rzpOrder = $api->order->create([
            'amount' => $amountPaise,
            'currency' => 'INR',
            'receipt' => $incrementId,
            'payment_capture' => 1,
            'notes' => $notes,
        ]);

        return [
            'id' => (string) $rzpOrder['id'],
            'amount' => (int) $rzpOrder['amount'],
            'currency' => (string) ($rzpOrder['currency'] ?? 'INR'),
        ];
    }

    /**
     * Verify a Razorpay Checkout response signature and confirm the order.
     */
    public function verify(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'razorpay_order_id' => 'required|string|max:100',
            'razorpay_payment_id' => 'required|string|max:100',
            'razorpay_signature' => 'required|string|max:256',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'payment_status' => 'FAILED',
                'message' => $validator->errors()->first(),
            ], 422);
        }

        if (! self::hasCredentials()) {
            return response()->json([
                'success' => false,
                'payment_status' => 'FAILED',
                'message' => 'Razorpay payment gateway is not configured on the server.',
            ], 500);
        }

        $rzpOrderId = trim($request->input('razorpay_order_id'));
        $rzpPaymentId = trim($request->input('razorpay_payment_id'));
        $rzpSignature = trim($request->input('razorpay_signature'));

        $payRec = $this->findPaymentByRazorpayOrderId($rzpOrderId);
        if (! $payRec) {
            return response()->json([
                'success' => false,
                'payment_status' => 'FAILED',
                'message' => 'No matching order was found for this Razorpay order ID.',
            ], 404);
        }

        $order = DB::table('orders')->where('id', $payRec->order_id)->first();
        if (! $order) {
            return response()->json([
                'success' => false,
                'payment_status' => 'FAILED',
                'message' => 'Associated order not found.',
            ], 404);
        }

        $expectedSignature = hash_hmac(
            'sha256',
            $rzpOrderId.'|'.$rzpPaymentId,
            (string) config('services.razorpay.key_secret')
        );

        if (! hash_equals($expectedSignature, $rzpSignature)) {
            Log::warning('Razorpay signature mismatch', [
                'order_id' => $order->id,
                'increment_id' => $order->increment_id,
                'razorpay_order_id' => $rzpOrderId,
                'razorpay_payment_id' => $rzpPaymentId,
            ]);

            return response()->json([
                'success' => false,
                'payment_status' => 'FAILED',
                'message' => 'Payment signature verification failed.',
            ], 400);
        }

        return $this->finalizeVerifiedPayment(
            $order,
            $payRec,
            $rzpOrderId,
            $rzpPaymentId,
            $rzpSignature,
            'checkout_verify'
        );
    }

    /**
     * Record a failed or dismissed Razorpay payment attempt without altering paid orders.
     */
    public function failed(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'razorpay_order_id' => 'required|string|max:100',
            'razorpay_payment_id' => 'nullable|string|max:100',
            'code' => 'nullable|string|max:100',
            'reason' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $rzpOrderId = trim($request->input('razorpay_order_id'));
        $payRec = $this->findPaymentByRazorpayOrderId($rzpOrderId);

        if (! $payRec) {
            return response()->json(['success' => true]);
        }

        $order = DB::table('orders')->where('id', $payRec->order_id)->first();
        if (! $order || ! in_array(strtolower((string) $order->status), ['pending', 'pending_payment'], true)) {
            return response()->json(['success' => true]);
        }

        $additional = json_decode((string) $payRec->additional, true) ?: [];
        $additional['status'] = ($request->input('code') === 'DISMISSED') ? 'CANCELLED' : 'FAILED';
        $additional['last_payment_id'] = $request->input('razorpay_payment_id');
        $additional['failure_code'] = $request->input('code');
        $additional['failure_reason'] = $request->input('reason');
        $additional['updated_at'] = now()->toIso8601String();

        DB::table('order_payment')->where('id', $payRec->id)->update([
            'additional' => json_encode($additional),
            'updated_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'increment_id' => $order->increment_id,
        ]);
    }

    /**
     * Handle Razorpay server-to-server webhook events with HMAC signature verification.
     */
    public function webhook(Request $request): JsonResponse
    {
        $webhookSecret = (string) config('services.razorpay.webhook_secret', '');
        if ($webhookSecret === '') {
            return response()->json([
                'success' => false,
                'message' => 'Razorpay webhook secret is not configured.',
            ], 400);
        }

        $signature = (string) $request->header('X-Razorpay-Signature', '');
        $rawBody = $request->getContent();
        $expected = hash_hmac('sha256', $rawBody, $webhookSecret);

        if ($signature === '' || ! hash_equals($expected, $signature)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid webhook signature.',
            ], 400);
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            return response()->json(['success' => false, 'message' => 'Invalid JSON payload.'], 400);
        }

        $event = $payload['event'] ?? '';
        if (! in_array($event, ['payment.captured', 'order.paid'], true)) {
            return response()->json(['success' => true, 'ignored' => $event]);
        }

        $paymentEntity = $payload['payload']['payment']['entity'] ?? [];
        $rzpOrderId = (string) ($paymentEntity['order_id'] ?? ($payload['payload']['order']['entity']['id'] ?? ''));
        $rzpPaymentId = (string) ($paymentEntity['id'] ?? '');

        if ($rzpOrderId === '' || $rzpPaymentId === '') {
            return response()->json(['success' => true, 'ignored' => 'missing_ids']);
        }

        $payRec = $this->findPaymentByRazorpayOrderId($rzpOrderId);
        if (! $payRec) {
            return response()->json(['success' => true, 'ignored' => 'order_not_found']);
        }

        $order = DB::table('orders')->where('id', $payRec->order_id)->first();
        if (! $order) {
            return response()->json(['success' => true, 'ignored' => 'order_not_found']);
        }

        return $this->finalizeVerifiedPayment(
            $order,
            $payRec,
            $rzpOrderId,
            $rzpPaymentId,
            null,
            'webhook:'.$event
        );
    }

    /**
     * Authoritatively verify the payment with Razorpay API and mark the order paid idempotently.
     */
    private function finalizeVerifiedPayment(
        object $order,
        object $payRec,
        string $rzpOrderId,
        string $rzpPaymentId,
        ?string $rzpSignature,
        string $source
    ): JsonResponse {
        $existingAdditional = json_decode((string) $payRec->additional, true) ?: [];

        // Replay protection: never allow the same Razorpay payment ID across two different orders.
        if (Schema::hasTable('order_transactions')) {
            $usedElsewhere = DB::table('order_transactions')
                ->where('transaction_id', $rzpPaymentId)
                ->where('order_id', '!=', $order->id)
                ->exists();

            if ($usedElsewhere) {
                return response()->json([
                    'success' => false,
                    'payment_status' => 'FAILED',
                    'message' => 'This payment ID has already been applied to another order.',
                ], 400);
            }
        }

        // Fast path: idempotent retry for an already confirmed payment.
        if (
            ($existingAdditional['status'] ?? null) === 'PAID'
            && ($existingAdditional['razorpay_payment_id'] ?? null) === $rzpPaymentId
        ) {
            return $this->buildConfirmedResponse($order, $rzpOrderId, $rzpPaymentId);
        }

        try {
            $api = self::makeApi();
            $rzpPayment = $api->payment->fetch($rzpPaymentId);
        } catch (\Throwable $e) {
            Log::error('Razorpay payment fetch failed', [
                'order_id' => $order->id,
                'razorpay_payment_id' => $rzpPaymentId,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'payment_status' => 'PENDING',
                'message' => 'Unable to confirm payment with Razorpay right now. Please contact support with your payment ID if money was debited.',
            ], 502);
        }

        $fetchedOrderId = (string) ($rzpPayment->order_id ?? '');
        $fetchedStatus = strtolower((string) ($rzpPayment->status ?? ''));
        $fetchedCurrency = strtoupper((string) ($rzpPayment->currency ?? ''));
        $fetchedAmount = (int) ($rzpPayment->amount ?? 0);
        $expectedAmount = (int) round(((float) $order->base_grand_total) * 100);

        if (
            $fetchedOrderId !== $rzpOrderId
            || ! in_array($fetchedStatus, self::PAID_STATUSES, true)
            || $fetchedCurrency !== 'INR'
            || $fetchedAmount !== $expectedAmount
        ) {
            Log::warning('Razorpay payment validation failed', [
                'order_id' => $order->id,
                'fetched_order_id' => $fetchedOrderId,
                'expected_order_id' => $rzpOrderId,
                'fetched_status' => $fetchedStatus,
                'fetched_currency' => $fetchedCurrency,
                'fetched_amount' => $fetchedAmount,
                'expected_amount' => $expectedAmount,
            ]);

            return response()->json([
                'success' => false,
                'payment_status' => 'FAILED',
                'message' => 'Payment details did not match this order. If debited, please contact support.',
            ], 400);
        }

        $paymentData = [
            'razorpay_order_id' => $rzpOrderId,
            'razorpay_payment_id' => $rzpPaymentId,
            'razorpay_method' => $rzpPayment->method ?? null,
            'razorpay_status' => $fetchedStatus,
            'amount_paid' => $fetchedAmount / 100,
            'currency' => $fetchedCurrency,
            'source' => $source,
        ];

        DB::transaction(function () use ($order, $payRec, $rzpOrderId, $rzpPaymentId, $rzpSignature, $fetchedStatus, $fetchedAmount, $paymentData, $source) {
            $lockedOrder = DB::table('orders')->where('id', $order->id)->lockForUpdate()->first();
            if (! $lockedOrder) {
                return;
            }

            if (in_array(strtolower((string) $lockedOrder->status), ['pending', 'pending_payment'], true)) {
                DB::table('orders')->where('id', $order->id)->update([
                    'status' => 'processing',
                    'updated_at' => now(),
                ]);
            }

            $existingAdd = json_decode((string) DB::table('order_payment')->where('id', $payRec->id)->value('additional'), true) ?: [];
            DB::table('order_payment')->where('id', $payRec->id)->update([
                'additional' => json_encode(array_merge($existingAdd, [
                    'razorpay_order_id' => $rzpOrderId,
                    'razorpay_payment_id' => $rzpPaymentId,
                    'razorpay_method' => $paymentData['razorpay_method'],
                    'razorpay_status' => $fetchedStatus,
                    'amount_paid' => $fetchedAmount / 100,
                    'status' => 'PAID',
                    'environment' => self::isLiveMode() ? 'live' : 'test',
                    'verified_via' => $source,
                    'verified_at' => now()->toIso8601String(),
                ])),
                'updated_at' => now(),
            ]);

            if (Schema::hasTable('order_transactions')) {
                $txExists = DB::table('order_transactions')
                    ->where('order_id', $order->id)
                    ->where('transaction_id', $rzpPaymentId)
                    ->exists();

                if (! $txExists) {
                    $txData = $paymentData;
                    if ($rzpSignature !== null) {
                        $txData['razorpay_signature'] = $rzpSignature;
                    }

                    DB::table('order_transactions')->insert([
                        'order_id' => $order->id,
                        'transaction_id' => $rzpPaymentId,
                        'status' => $fetchedStatus === 'captured' ? 'paid' : 'authorized',
                        'type' => 'capture',
                        'amount' => (float) $order->grand_total,
                        'payment_method' => 'razorpay',
                        'data' => json_encode($txData),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            if (Schema::hasTable('shipments')) {
                $hasShipment = DB::table('shipments')->where('order_id', $order->id)->exists();
                if (! $hasShipment) {
                    $delhiveryAwb = 'DLHV'.random_int(2840000000, 9999999999);
                    DB::table('shipments')->insert([
                        'status' => 'processing',
                        'total_qty' => $order->total_qty_ordered ?? 1,
                        'total_weight' => 15.0 * max(1, (int) ($order->total_qty_ordered ?? 1)),
                        'carrier_code' => 'delhivery',
                        'carrier_title' => 'Delhivery Surface Express',
                        'track_number' => $delhiveryAwb,
                        'customer_id' => $order->customer_id ?? null,
                        'order_id' => $order->id,
                        'inventory_source_id' => 1,
                        'inventory_source_name' => 'VIZERESIN Central Chemical Hub (Ahmedabad)',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            if (! empty($order->customer_id) && Schema::hasTable('cart')) {
                $activeCart = DB::table('cart')
                    ->where('customer_id', $order->customer_id)
                    ->where('is_active', 1)
                    ->first();

                if ($activeCart) {
                    DB::table('cart_items')->where('cart_id', $activeCart->id)->delete();
                    DB::table('cart')->where('id', $activeCart->id)->update([
                        'is_active' => 0,
                        'items_count' => 0,
                        'items_qty' => 0,
                        'grand_total' => 0,
                        'sub_total' => 0,
                    ]);
                }
            }
        });

        $refreshedOrder = DB::table('orders')->where('id', $order->id)->first() ?: $order;

        return $this->buildConfirmedResponse($refreshedOrder, $rzpOrderId, $rzpPaymentId);
    }

    /**
     * Build a consistent JSON payload for confirmed Razorpay orders.
     */
    private function buildConfirmedResponse(object $order, string $rzpOrderId, string $rzpPaymentId): JsonResponse
    {
        $shipment = Schema::hasTable('shipments')
            ? DB::table('shipments')->where('order_id', $order->id)->first()
            : null;
        $delhiveryAwb = $shipment ? $shipment->track_number : null;

        $shippingAddr = DB::table('addresses')
            ->where('order_id', $order->id)
            ->where('address_type', 'order_shipping')
            ->first();

        return response()->json([
            'success' => true,
            'payment_status' => 'PAID',
            'message' => 'Payment verified successfully via Razorpay!',
            'order_id' => $order->id,
            'increment_id' => $order->increment_id,
            'grand_total' => (float) $order->grand_total,
            'razorpay_order_id' => $rzpOrderId,
            'razorpay_payment_id' => $rzpPaymentId,
            'carrier' => $shipment->carrier_title ?? 'Delhivery Surface Express',
            'delhivery_awb' => $delhiveryAwb,
            'delhivery_track_url' => $delhiveryAwb ? 'https://www.delhivery.com/track/package/'.$delhiveryAwb : null,
            'estimated_delivery' => Carbon::parse($order->created_at)->addDays(4)->format('d M Y'),
            'shipping_address' => $shippingAddr ? [
                'fullName' => $shippingAddr->first_name,
                'addressLine1' => $shippingAddr->address,
                'city' => $shippingAddr->city,
                'state' => $shippingAddr->state,
                'pincode' => $shippingAddr->postcode,
                'phone' => $shippingAddr->phone,
            ] : null,
        ]);
    }

    /**
     * Find a Razorpay order_payment row using exact JSON matching rather than loose substring search.
     */
    private function findPaymentByRazorpayOrderId(string $rzpOrderId): ?object
    {
        if (! Schema::hasTable('order_payment')) {
            return null;
        }

        $candidates = DB::table('order_payment')
            ->where('method', 'razorpay')
            ->where('additional', 'like', '%'.$rzpOrderId.'%')
            ->orderByDesc('id')
            ->get();

        foreach ($candidates as $candidate) {
            $additional = json_decode((string) $candidate->additional, true);
            if (is_array($additional) && ($additional['razorpay_order_id'] ?? null) === $rzpOrderId) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Create a configured Razorpay SDK client instance.
     */
    private static function makeApi(): Api
    {
        return new Api(
            (string) config('services.razorpay.key_id'),
            (string) config('services.razorpay.key_secret')
        );
    }
}
