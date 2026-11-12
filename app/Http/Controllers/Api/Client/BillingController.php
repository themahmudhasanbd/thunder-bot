<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Services\ThunderBot\BillingService;
use App\Services\ThunderBot\PlanLimitService;
use App\Services\ThunderBot\UddoktaPayService;
use Illuminate\Http\Request;
use App\Services\ThunderBot\PortalQueryService;

class BillingController extends Controller
{
    public function __construct(
        protected PlanLimitService $limits,
        protected BillingService $billing,
    ) {}

    /**
     * The client's own plan, subscription, metered usage, overdue
     * invoices and subscription history.
     */
    public function show(Request $request)
    {
        return response()->json(
            PortalQueryService::billingSnapshot($request->user(), $this->limits)
        );
    }

    /**
     * Where to send money + how to submit the TrxID.
     */
    public function paymentInstructions()
    {
        return response()->json([
            'instructions' => $this->billing->paymentInstructions(),
        ]);
    }
}
