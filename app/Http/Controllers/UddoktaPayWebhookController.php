<?php

namespace App\Http\Controllers;

use App\Exceptions\ThunderBot\UddoktaPayException;
use App\Models\Invoice;
use App\Services\ThunderBot\BillingService;
use App\Services\ThunderBot\UddoktaPayService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * UddoktaPay payment webhook.
 *
 * Authenticity: UddoktaPay echoes the RT-UDDOKTAPAY-API-KEY header back —
 * compared with hash_equals against the stored key (401 on mismatch).
 * There is no HMAC.
 *
 * The redirect/w webhook payload is NOT proof of payment: every delivery
 * is re-verified server-side via verify-payment before anything is
 * fulfilled. Fulfillment is idempotent — double delivery yields one
 * receipt.
 *
 * Always returns 200 {"ok":true} on the happy path (except 401/503) so
 * UddoktaPay does not retry-storm on transient issues.
 */
class UddoktaPayWebhookController extends Controller
{
    public function handle(Request $request, UddoktaPayService $pay, BillingService $billing)
    {
        if (! $pay->isConfigured()) {
            return response()->json(['ok' => false, 'code' => 'uddoktapay_not_configured'], 503);
        }

        $presented = (string) $request->header('RT-UDDOKTAPAY-API-KEY', '');
        if ($presented === '' || ! hash_equals($pay->apiKey(), $presented)) {
            Log::warning('thunderbot.uddoktapay.webhook_unauthorized');

            return response()->json(['ok' => false], 401);
        }

        $payload = $request->json()->all();
        if (! is_array($payload)) {
            $payload = [];
        }

        $gatewayInvoiceId = isset($payload['invoice_id']) ? (string) $payload['invoice_id'] : null;

        $invoice = $gatewayInvoiceId
            ? Invoice::where('uddoktapay_invoice_id', $gatewayInvoiceId)->first()
            : null;

        if (! $invoice) {
            // Fallback: our own invoice UUID stored in the charge metadata.
            $ours = $payload['metadata']['invoice_id'] ?? null;
            $invoice = is_string($ours) ? Invoice::find($ours) : null;
        }

        if (! $invoice) {
            Log::warning('thunderbot.uddoktapay.webhook_unknown_invoice', [
                'gateway_invoice_id' => $gatewayInvoiceId,
            ]);

            return response()->json(['ok' => true]);
        }

        // Backfill the gateway invoice id for future deliveries.
        if ($gatewayInvoiceId && ! $invoice->uddoktapay_invoice_id) {
            $invoice->update(['uddoktapay_invoice_id' => $gatewayInvoiceId]);
        }

        // The redirect is not proof — always re-verify server-side.
        $verifyId = $invoice->uddoktapay_invoice_id ?: $gatewayInvoiceId;
        if (! $verifyId) {
            return response()->json(['ok' => true]);
        }

        try {
            $result = $pay->verifyPayment($verifyId);
        } catch (UddoktaPayException $e) {
            Log::warning('thunderbot.uddoktapay.webhook_verify_failed', [
                'invoice_id' => $invoice->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['ok' => true]);
        }

        if (($result['status'] ?? 'error') === 'completed') {
            $billing->recordOnlinePayment($invoice, [
                'transaction_id' => $result['transaction_id'] ?: $verifyId,
                'payment_method' => $result['payment_method'],
                'sender_number' => $result['sender_number'],
                'amount' => $result['amount'] ?? $invoice->amount,
                'uddoktapay_invoice_id' => $verifyId,
            ]);
        } else {
            Log::info('thunderbot.uddoktapay.webhook_not_completed', [
                'invoice_id' => $invoice->id,
                'status' => $result['status'] ?? null,
            ]);
        }

        return response()->json(['ok' => true]);
    }
}
