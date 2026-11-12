<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PaymentMethod;
use App\Models\PaymentRequest;
use App\Services\ThunderBot\PaymentService;
use Illuminate\Http\Request;

/**
 * Public payment page API (no auth — identified by the secret token).
 * Throttled; reveals only what a payer needs to see.
 */
class PublicPayController extends Controller
{
    public function show(string $token)
    {
        $request = $this->find($token);

        if ($request->isExpired()) {
            PaymentService::expireStale();
            $request->refresh();
        }

        $method = $request->paymentMethod;

        return response()->json([
            'provider' => $request->provider,
            'provider_label' => PaymentMethod::PROVIDER_LABELS[$request->provider] ?? $request->provider,
            'account_type' => $method?->account_type,
            'account_number' => $method?->account_number,
            'amount' => $request->amount,
            'currency' => $request->currency,
            'order_number' => $request->order?->order_number,
            'status' => $request->status,
            'expires_at' => $request->expires_at,
        ]);
    }

    public function confirm(Request $request, string $token)
    {
        $paymentRequest = $this->find($token);

        if ($paymentRequest->isExpired()) {
            PaymentService::expireStale();
            $paymentRequest->refresh();
        }

        $data = $request->validate([
            // bKash/Nagad/Rocket TrxIDs are ~8-12 alphanumerics.
            'trx_id' => ['required', 'string', 'regex:/^[A-Za-z0-9]{6,16}$/', 'max:32'],
        ]);

        if ($paymentRequest->status !== 'pending') {
            return response()->json([
                'message' => $paymentRequest->status === 'paid'
                    ? 'This payment was already confirmed.'
                    : 'This payment link is no longer active.',
            ], 422);
        }

        $paymentRequest = PaymentService::markVerifying($paymentRequest, strtoupper($data['trx_id']));

        return response()->json([
            'status' => $paymentRequest->status,
            'message' => 'TrxID received. The store will verify your payment shortly.',
        ]);
    }

    protected function find(string $token): PaymentRequest
    {
        $request = PaymentRequest::with(['paymentMethod', 'order:id,order_number'])
            ->where('token', $token)
            ->first();

        abort_if(!$request, 404);

        return $request;
    }
}
