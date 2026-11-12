<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesIndex;
use App\Models\SubscriptionPayment;
use App\Services\ThunderBot\BillingService;
use Illuminate\Http\Request;

class PaymentClaimController extends Controller
{
    use PaginatesIndex;

    public function __construct(protected BillingService $billing) {}

    protected function claimShape(SubscriptionPayment $p): array
    {
        return [
            'id' => $p->id,
            'workspace' => $p->workspace ? ['id' => $p->workspace->id, 'name' => $p->workspace->name] : null,
            'invoice' => $p->invoice ? [
                'id' => $p->invoice->id,
                'number' => $p->invoice->number,
                'amount' => $p->invoice->amount,
            ] : null,
            'method' => $p->method,
            'trx_id' => $p->trx_id,
            'sender_msisdn' => $p->sender_msisdn,
            'amount' => $p->amount,
            'paid_at' => $p->paid_at?->toDateTimeString(),
            'status' => $p->status,
            'notes' => $p->notes,
            'created_at' => $p->created_at?->toDateTimeString(),
        ];
    }

    public function index(Request $request)
    {
        $data = $request->validate([
            'status' => ['nullable', 'string', 'in:'.implode(',', SubscriptionPayment::STATUSES)],
        ]);

        $query = SubscriptionPayment::with(['workspace:id,name', 'invoice:id,number,amount'])
            ->orderByDesc('created_at');

        if (!empty($data['status'])) {
            $query->where('status', $data['status']);
        }

        $page = $query->paginate($this->perPage($request));

        return response()->json([
            'claims' => $page->getCollection()->map(fn (SubscriptionPayment $p) => $this->claimShape($p))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * Verify a claim: activates the subscription, marks the invoice paid
     * and issues a receipt — atomically.
     */
    public function verify(Request $request, SubscriptionPayment $payment)
    {
        try {
            $result = $this->billing->verifyPayment($payment->loadMissing('invoice', 'workspace'), $request->user());
        } catch (\LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'payment' => $this->claimShape($result['payment']),
            'receipt' => [
                'id' => $result['receipt']->id,
                'number' => $result['receipt']->number,
                'amount' => $result['receipt']->amount,
            ],
            'subscription' => [
                'id' => $result['subscription']->id,
                'status' => $result['subscription']->status,
                'plan' => $result['subscription']->plan ? ['id' => $result['subscription']->plan->id, 'name' => $result['subscription']->plan->name] : null,
                'starts_at' => $result['subscription']->starts_at?->toDateTimeString(),
                'ends_at' => $result['subscription']->ends_at?->toDateTimeString(),
            ],
        ]);
    }

    public function reject(Request $request, SubscriptionPayment $payment)
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $payment = $this->billing->rejectPayment($payment, $request->user(), $data['reason']);
        } catch (\LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['payment' => $this->claimShape($payment)]);
    }
}
