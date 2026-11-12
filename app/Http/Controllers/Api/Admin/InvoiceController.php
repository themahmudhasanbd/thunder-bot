<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesIndex;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Workspace;
use App\Services\ThunderBot\BillingService;
use Illuminate\Http\Request;

class InvoiceController extends Controller
{
    use PaginatesIndex;

    public function __construct(protected BillingService $billing) {}

    protected function invoiceShape(Invoice $i): array
    {
        return [
            'id' => $i->id,
            'number' => $i->number,
            'workspace' => $i->workspace ? ['id' => $i->workspace->id, 'name' => $i->workspace->name] : null,
            'plan' => $i->plan ? ['id' => $i->plan->id, 'name' => $i->plan->name] : null,
            'period_start' => $i->period_start?->toDateTimeString(),
            'period_end' => $i->period_end?->toDateTimeString(),
            'amount' => $i->amount,
            'currency' => $i->currency,
            'status' => $i->status,
            'due_at' => $i->due_at?->toDateTimeString(),
            'issued_at' => $i->issued_at?->toDateTimeString(),
            'paid_at' => $i->paid_at?->toDateTimeString(),
        ];
    }

    public function index(Request $request)
    {
        $data = $request->validate([
            'workspace_id' => ['nullable', 'uuid', 'exists:workspaces,id'],
            'status' => ['nullable', 'string', 'in:'.implode(',', Invoice::STATUSES)],
        ]);

        $query = Invoice::with(['workspace:id,name', 'plan:id,name'])
            ->orderByDesc('issued_at');

        if (!empty($data['workspace_id'])) {
            $query->where('workspace_id', $data['workspace_id']);
        }
        if (!empty($data['status'])) {
            $query->where('status', $data['status']);
        }

        $page = $query->paginate($this->perPage($request));

        return response()->json([
            'invoices' => $page->getCollection()->map(fn (Invoice $i) => $this->invoiceShape($i))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'workspace_id' => ['required', 'uuid', 'exists:workspaces,id'],
            'plan_id' => ['required', 'uuid', 'exists:plans,id'],
            'period_start' => ['nullable', 'date'],
            'period_end' => ['nullable', 'date', 'after_or_equal:period_start'],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'due_in_days' => ['nullable', 'integer', 'min:0', 'max:90'],
        ]);

        $invoice = $this->billing->issueInvoice(
            Workspace::findOrFail($data['workspace_id']),
            Plan::findOrFail($data['plan_id']),
            isset($data['period_start']) ? new \DateTimeImmutable($data['period_start']) : null,
            isset($data['period_end']) ? new \DateTimeImmutable($data['period_end']) : null,
            isset($data['amount']) ? (float) $data['amount'] : null,
            $data['due_in_days'] ?? 3,
            null,
            $request->user(),
        );

        return response()->json(['invoice' => $this->invoiceShape($invoice->load(['workspace:id,name', 'plan:id,name']))], 201);
    }

    public function void(Request $request, Invoice $invoice)
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $invoice = $this->billing->voidInvoice($invoice, $request->user(), $data['reason']);
        } catch (\LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['invoice' => $this->invoiceShape($invoice->load(['workspace:id,name', 'plan:id,name']))]);
    }
}
