<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesIndex;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Services\ThunderBot\PortalQueryService;
use App\Support\CsvSanitizer;

class OrderController extends Controller
{
    use PaginatesIndex;

    protected function scoped(Request $request)
    {
        return Order::where('workspace_id', $request->user()->workspace->id);
    }

    public function index(Request $request)
    {
        $orders = PortalQueryService::orders($request->user()->workspace->id, [
            'status' => $request->query('status'),
            'search' => $request->query('search'),
            'page' => $request->query('page'),
            'per_page' => $request->query('per_page'),
        ]);

        return response()->json([
            'data' => $orders->getCollection()->map(fn ($o) => $o->toDashboardArray())->values(),
            'meta' => [
                'current_page' => $orders->currentPage(),
                'last_page' => $orders->lastPage(),
                'per_page' => $orders->perPage(),
                'total' => $orders->total(),
            ],
        ]);
    }

    /**
     * Streamed CSV export honoring the same filters as index.
     * Throttled at the route level (10/min).
     */
    public function export(Request $request)
    {
        $query = $this->scoped($request)->latest('created_at');

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('search')) {
            $this->applySearch($query, $request->query('search'));
        }

        $filename = 'orders-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Order number', 'Status', 'Customer name', 'Phone', 'Address', 'Items', 'Coupon', 'Discount', 'Total', 'Currency', 'Created at']);

            $query->orderBy('created_at')->chunk(500, function ($orders) use ($out) {
                foreach ($orders as $order) {
                    $items = collect($order->items ?? [])
                        ->map(fn ($i) => ($i['name'] ?? 'Item').' x'.(int) ($i['qty'] ?? 1))
                        ->implode('; ');
                    fputcsv($out, CsvSanitizer::row([
                        $order->order_number,
                        $order->status,
                        $order->customer_name,
                        $order->customer_phone,
                        $order->customer_address,
                        $items,
                        $order->coupon_code,
                        $order->discount_amount,
                        $order->total,
                        $order->currency,
                        $order->created_at?->toDateTimeString(),
                    ]));
                }
            });

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    public function show(Request $request, Order $order)
    {
        $this->authorizeOrder($request, $order);

        return response()->json(['order' => $order->toDashboardArray()]);
    }

    public function update(Request $request, Order $order)
    {
        $this->authorizeOrder($request, $order);

        $data = $request->validate([
            'status' => ['required', Rule::in(Order::STATUSES)],
        ]);

        $order->update(['status' => $data['status']]);

        return response()->json(['order' => $order->fresh()->toDashboardArray()]);
    }

    protected function authorizeOrder(Request $request, Order $order): void
    {
        if ($order->workspace_id !== $request->user()->workspace->id) {
            abort(403, 'Forbidden.');
        }
    }

    /** ?search= matches order number, customer name, phone. */
    protected function applySearch($query, string $search): void
    {
        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
        $query->where(function ($q) use ($like) {
            $q->where('order_number', 'like', $like)
                ->orWhere('customer_name', 'like', $like)
                ->orWhere('customer_phone', 'like', $like);
        });
    }
}
