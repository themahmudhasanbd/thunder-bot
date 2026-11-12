<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesIndex;
use App\Models\Receipt;
use Illuminate\Http\Request;

class ReceiptController extends Controller
{
    use PaginatesIndex;

    public function index(Request $request)
    {
        $workspace = $request->user()->workspace;

        $receipts = Receipt::with('invoice:id,number')
            ->whereHas('invoice', fn ($q) => $q->where('workspace_id', $workspace->id))
            ->orderByDesc('verified_at')
            ->paginate($this->perPage($request, 25));

        return response()->json([
            'receipts' => $receipts->getCollection()->map(fn (Receipt $r) => [
                'id' => $r->id,
                'number' => $r->number,
                'invoice_number' => $r->invoice?->number,
                'amount' => $r->amount,
                'method' => $r->method,
                'trx_id' => $r->trx_id,
                'verified_at' => $r->verified_at?->toDateTimeString(),
            ])->values(),
            'meta' => [
                'current_page' => $receipts->currentPage(),
                'last_page' => $receipts->lastPage(),
                'per_page' => $receipts->perPage(),
                'total' => $receipts->total(),
            ],
        ]);
    }
}
