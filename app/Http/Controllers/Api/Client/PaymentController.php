<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesIndex;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\PaymentRequest;
use App\Services\ThunderBot\PaymentService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Client dashboard: bKash/Nagad/Rocket receive numbers and payment requests.
 */
class PaymentController extends Controller
{
    use PaginatesIndex;

    // ---------- Payment methods ----------

    public function indexMethods(Request $request)
    {
        $methods = PaymentMethod::where('workspace_id', $request->user()->workspace_id)
            ->orderByDesc('is_default')
            ->latest()
            ->paginate($this->perPage($request, 25));

        return response()->json([
            'methods' => $methods->getCollection()->values(),
            'meta' => [
                'current_page' => $methods->currentPage(),
                'last_page' => $methods->lastPage(),
                'per_page' => $methods->perPage(),
                'total' => $methods->total(),
            ],
        ]);
    }

    public function storeMethod(Request $request)
    {
        $data = $request->validate([
            'provider' => ['required', Rule::in(PaymentMethod::PROVIDERS)],
            'account_type' => ['required', Rule::in(['personal', 'merchant'])],
            // BD mobile numbers: 01XXXXXXXXX (11 digits).
            'account_number' => ['required', 'regex:/^01[3-9]\d{8}$/'],
            'label' => ['nullable', 'string', 'max:120'],
            'is_active' => ['sometimes', 'boolean'],
            'is_default' => ['sometimes', 'boolean'],
        ]);

        $workspaceId = $request->user()->workspace_id;

        $method = PaymentMethod::create([
            'workspace_id' => $workspaceId,
            'provider' => $data['provider'],
            'account_type' => $data['account_type'],
            'account_number' => $data['account_number'],
            'label' => $data['label'] ?? null,
            'is_active' => $data['is_active'] ?? true,
            'is_default' => $data['is_default'] ?? false,
        ]);

        if ($method->is_default) {
            PaymentMethod::where('workspace_id', $workspaceId)
                ->where('id', '!=', $method->id)
                ->update(['is_default' => false]);
        }

        return response()->json(['method' => $method], 201);
    }

    public function destroyMethod(Request $request, PaymentMethod $method)
    {
        $this->authorizeMethod($request, $method);
        $method->delete();

        return response()->json(['ok' => true]);
    }

    // ---------- Payment requests ----------

    public function indexRequests(Request $request)
    {
        $query = PaymentRequest::where('workspace_id', $request->user()->workspace_id)
            ->with(['order:id,order_number', 'paymentMethod:id,provider,account_number'])
            ->latest('created_at');

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        $requests = $query->paginate($this->perPage($request));

        return response()->json([
            'data' => $requests->getCollection()->map(fn (PaymentRequest $r) => $this->serialize($r))->values(),
            'meta' => [
                'current_page' => $requests->currentPage(),
                'last_page' => $requests->lastPage(),
                'per_page' => $requests->perPage(),
                'total' => $requests->total(),
            ],
        ]);
    }

    /** Create an advance payment request for an order. Returns the pay link. */
    public function createForOrder(Request $request, Order $order)
    {
        $this->authorizeOrder($request, $order);

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:1', 'max:1000000'],
            'provider' => ['nullable', Rule::in(PaymentMethod::PROVIDERS)],
            'expires_hours' => ['sometimes', 'integer', 'min:1', 'max:168'],
        ]);

        if (PaymentRequest::where('order_id', $order->id)->whereIn('status', ['pending', 'verifying'])->exists()) {
            return response()->json(['message' => 'This order already has an open payment request.'], 422);
        }

        try {
            $paymentRequest = PaymentService::createRequest(
                $request->user()->workspace_id,
                (float) $data['amount'],
                $data['provider'] ?? null,
                $order,
                $order->conversation_id,
                $data['expires_hours'] ?? 48,
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'request' => $this->serialize($paymentRequest),
            'pay_url' => $paymentRequest->payUrl(),
            'instructions' => PaymentService::instructionText($paymentRequest),
        ], 201);
    }

    public function verify(Request $request, PaymentRequest $paymentRequest)
    {
        $this->authorizeRequest($request, $paymentRequest);

        $data = $request->validate([
            'trx_id' => ['nullable', 'string', 'max:64'],
        ]);

        if (!in_array($paymentRequest->status, ['pending', 'verifying'], true)) {
            return response()->json(['message' => 'Only open payment requests can be verified.'], 422);
        }

        $paymentRequest = PaymentService::markPaid($paymentRequest, $data['trx_id'] ?? null);

        return response()->json(['request' => $this->serialize($paymentRequest)]);
    }

    public function cancel(Request $request, PaymentRequest $paymentRequest)
    {
        $this->authorizeRequest($request, $paymentRequest);

        if (!in_array($paymentRequest->status, ['pending', 'verifying'], true)) {
            return response()->json(['message' => 'Only open payment requests can be cancelled.'], 422);
        }

        $paymentRequest = PaymentService::cancel($paymentRequest);

        return response()->json(['request' => $this->serialize($paymentRequest)]);
    }

    // ---------- helpers ----------

    protected function serialize(PaymentRequest $request): array
    {
        return [
            'id' => $request->id,
            'order_id' => $request->order_id,
            'order_number' => $request->order?->order_number,
            'provider' => $request->provider,
            'provider_label' => PaymentMethod::PROVIDER_LABELS[$request->provider] ?? $request->provider,
            'amount' => $request->amount,
            'currency' => $request->currency,
            'status' => $request->status,
            'trx_id' => $request->trx_id,
            'pay_url' => $request->payUrl(),
            'account_number' => $request->paymentMethod?->account_number,
            'requested_at' => $request->requested_at,
            'expires_at' => $request->expires_at,
            'verified_at' => $request->verified_at,
            'created_at' => $request->created_at,
        ];
    }

    protected function authorizeMethod(Request $request, PaymentMethod $method): void
    {
        if ($method->workspace_id !== $request->user()->workspace_id) {
            abort(404);
        }
    }

    protected function authorizeRequest(Request $request, PaymentRequest $paymentRequest): void
    {
        if ($paymentRequest->workspace_id !== $request->user()->workspace_id) {
            abort(404);
        }
    }

    protected function authorizeOrder(Request $request, Order $order): void
    {
        if ($order->workspace_id !== $request->user()->workspace_id) {
            abort(404);
        }
    }
}
