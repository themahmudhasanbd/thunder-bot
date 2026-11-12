<?php

namespace App\Http\Controllers\Api\Client;

use App\Exceptions\ThunderBot\UddoktaPayException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesIndex;
use App\Models\Invoice;
use App\Services\ThunderBot\UddoktaPayService;
use Illuminate\Http\Request;
use App\Services\ThunderBot\PortalQueryService;

class InvoiceController extends Controller
{
    use PaginatesIndex;

    public function index(Request $request)
    {
        $invoices = PortalQueryService::invoices($request->user()->workspace->id, [
            'page' => $request->query('page'),
            'per_page' => $request->query('per_page'),
        ]);

        return response()->json([
            'invoices' => $invoices->getCollection()->map(fn ($i) => PortalQueryService::invoiceRow($i))->values(),
            'meta' => [
                'current_page' => $invoices->currentPage(),
                'last_page' => $invoices->lastPage(),
                'per_page' => $invoices->perPage(),
                'total' => $invoices->total(),
            ],
            'uddoktapay_enabled' => app(UddoktaPayService::class)->isConfigured(),
        ]);
    }

    /**
     * Start an online (UddoktaPay) payment for one of the client's own
     * open invoices. Returns the gateway payment URL to redirect to.
     *
     * The redirect is NOT proof of payment — fulfillment happens via the
     * /webhooks/uddoktapay webhook after server-side re-verification.
     */
    public function payOnline(Request $request, string $invoice, UddoktaPayService $pay)
    {
        $workspace = $request->user()->workspace;

        // Scoped lookup → 404 when the invoice belongs to another workspace.
        $inv = Invoice::where('workspace_id', $workspace->id)->findOrFail($invoice);

        if (! $pay->isConfigured()) {
            return response()->json([
                'code' => 'uddoktapay_not_configured',
                'message' => 'Online payment is not configured right now. Please use the manual payment instructions or contact support.',
            ], 503);
        }

        if (! $inv->isOpen()) {
            return response()->json([
                'code' => 'invoice_not_payable',
                'message' => "Invoice {$inv->number} is {$inv->status} and cannot be paid online.",
            ], 422);
        }

        try {
            $charge = $pay->createCharge($inv, $request->user());
        } catch (UddoktaPayException $e) {
            return response()->json([
                'code' => 'uddoktapay_charge_failed',
                'message' => $e->getMessage(),
            ], 502);
        }

        return response()->json(['payment_url' => $charge['payment_url']]);
    }
}
