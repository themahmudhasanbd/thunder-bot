<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesIndex;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Support\CsvSanitizer;

class OrderController extends Controller
{
    use PaginatesIndex;

    public function index(Request $request)
    {
        $query = Order::with('workspace')->latest('created_at');

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('workspace_id')) {
            $query->where('workspace_id', $request->query('workspace_id'));
        }

        if ($request->filled('search')) {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $request->query('search')).'%';
            $query->where(function ($q) use ($like) {
                $q->where('order_number', 'like', $like)
                    ->orWhere('customer_name', 'like', $like)
                    ->orWhere('customer_phone', 'like', $like);
            });
        }

        $orders = $query->paginate($this->perPage($request, 25));

        return response()->json([
            'data' => $orders->getCollection()->map(fn ($o) => array_merge(
                $o->toDashboardArray(),
                ['workspace' => $o->workspace ? ['id' => $o->workspace->id, 'name' => $o->workspace->name] : null]
            ))->values(),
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
        $query = Order::with('workspace')->latest('created_at');

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('workspace_id')) {
            $query->where('workspace_id', $request->query('workspace_id'));
        }

        if ($request->filled('search')) {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $request->query('search')).'%';
            $query->where(function ($q) use ($like) {
                $q->where('order_number', 'like', $like)
                    ->orWhere('customer_name', 'like', $like)
                    ->orWhere('customer_phone', 'like', $like);
            });
        }

        $filename = 'orders-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Order number', 'Workspace', 'Status', 'Customer name', 'Phone', 'Address', 'Items', 'Coupon', 'Discount', 'Total', 'Currency', 'Created at']);

            $query->orderBy('created_at')->chunk(500, function ($orders) use ($out) {
                foreach ($orders as $order) {
                    $items = collect($order->items ?? [])
                        ->map(fn ($i) => ($i['name'] ?? 'Item').' x'.(int) ($i['qty'] ?? 1))
                        ->implode('; ');
                    fputcsv($out, CsvSanitizer::row([
                        $order->order_number,
                        $order->workspace?->name,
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

    public function update(Request $request, Order $order)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(Order::STATUSES)],
        ]);

        $order->update(['status' => $data['status']]);

        return response()->json(['order' => $order->fresh()->toDashboardArray()]);
    }
}
