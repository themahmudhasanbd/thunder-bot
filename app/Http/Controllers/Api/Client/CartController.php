<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesIndex;
use App\Jobs\SendCartReminder;
use App\Models\CartSession;
use Illuminate\Http\Request;

/**
 * Client dashboard: abandoned-cart sessions, recovery stats, manual remind.
 */
class CartController extends Controller
{
    use PaginatesIndex;

    public function index(Request $request)
    {
        $workspaceId = $request->user()->workspace_id;

        $query = CartSession::where('workspace_id', $workspaceId)
            ->with('conversation:id,psid')
            ->latest('last_activity_at');

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        $sessions = $query->paginate($this->perPage($request));

        $abandoned = CartSession::where('workspace_id', $workspaceId)->where('status', 'abandoned')->count();
        $recovered = CartSession::where('workspace_id', $workspaceId)->where('status', 'recovered')->count();
        $ordered = CartSession::where('workspace_id', $workspaceId)->where('status', 'ordered')->count();

        $total = $abandoned + $recovered;

        return response()->json([
            'data' => $sessions->getCollection()->map(fn (CartSession $s) => [
                'id' => $s->id,
                'items' => $s->items ?? [],
                'item_names' => $s->itemNames(),
                'customer_name' => $s->customer_name,
                'customer_phone' => $s->customer_phone,
                'status' => $s->status,
                'reminders_sent' => $s->reminders_sent,
                'last_activity_at' => $s->last_activity_at,
                'abandoned_at' => $s->abandoned_at,
                'recovered_at' => $s->recovered_at,
            ])->values(),
            'meta' => [
                'current_page' => $sessions->currentPage(),
                'last_page' => $sessions->lastPage(),
                'per_page' => $sessions->perPage(),
                'total' => $sessions->total(),
            ],
            'stats' => [
                'abandoned' => $abandoned,
                'recovered' => $recovered,
                'ordered' => $ordered,
                'recovery_rate' => $total > 0 ? round($recovered / $total * 100, 1) : 0,
            ],
        ]);
    }

    /** Manually trigger a recovery reminder now (same guardrails apply). */
    public function remind(Request $request, CartSession $cartSession)
    {
        if ($cartSession->workspace_id !== $request->user()->workspace_id) {
            abort(404);
        }

        if ($cartSession->status !== 'abandoned') {
            return response()->json(['message' => 'Only abandoned carts can be reminded.'], 422);
        }

        SendCartReminder::dispatch($cartSession->id);

        return response()->json(['ok' => true]);
    }
}
