<?php

namespace App\Http\Controllers\Api\Client;

use App\Exceptions\ThunderBot\DuplicateTrxIdException;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\SubscriptionPayment;
use App\Services\ThunderBot\BillingService;
use Illuminate\Http\Request;

class PaymentClaimController extends Controller
{
    public function __construct(protected BillingService $billing) {}

    /**
     * Client submits an "I've paid" claim for one of their open invoices.
     */
    public function store(Request $request)
    {
        $workspace = $request->user()->workspace;

        $data = $request->validate([
            'invoice_id' => ['required', 'uuid', 'exists:invoices,id'],
            'method' => ['required', 'string', 'in:'.implode(',', SubscriptionPayment::METHODS)],
            'trx_id' => ['required', 'string', 'regex:/^[A-Za-z0-9]{6,32}$/'],
            'sender_msisdn' => ['nullable', 'string', 'max:20'],
            'amount' => ['required', 'numeric', 'gt:0'],
        ]);

        try {
            $payment = $this->billing->recordClaim(
                $workspace,
                $data['invoice_id'],
                $data['method'],
                $data['trx_id'],
                $data['sender_msisdn'] ?? null,
                (float) $data['amount'],
            );
        } catch (DuplicateTrxIdException $e) {
            return response()->json([
                'code' => 'duplicate_trx_id',
                'message' => 'This TrxID was already submitted. Please check the transaction ID and try again.',
            ], 409);
        } catch (\LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'payment' => [
                'id' => $payment->id,
                'invoice_id' => $payment->invoice_id,
                'method' => $payment->method,
                'trx_id' => $payment->trx_id,
                'amount' => $payment->amount,
                'status' => $payment->status,
                'created_at' => $payment->created_at?->toDateTimeString(),
            ],
        ], 201);
    }
}
