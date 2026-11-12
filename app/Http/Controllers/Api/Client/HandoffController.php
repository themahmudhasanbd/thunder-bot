<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesIndex;
use App\Models\Conversation;
use Illuminate\Http\Request;

/** The client's own conversations currently handed off to a human agent. */
class HandoffController extends Controller
{
    use PaginatesIndex;

    public function index(Request $request)
    {
        $workspace = $request->user()->workspace;

        $handoffs = Conversation::query()
            ->whereHas('page', fn ($q) => $q->where('workspace_id', $workspace->id))
            ->where('status', 'human')
            ->with(['page:id,page_id,name,workspace_id'])
            ->withCount('messages')
            ->latest('last_message_at')
            ->paginate($this->perPage($request, 25));

        return response()->json([
            'data' => $handoffs->getCollection()->map(fn ($c) => [
                'id' => $c->id,
                'psid' => $c->psid,
                'page_name' => $c->page->name,
                'status' => $c->status,
                'handoff_notes' => $c->handoff_notes,
                'last_message_at' => $c->last_message_at?->toDateTimeString(),
                'message_count' => $c->messages_count,
            ])->values(),
            'meta' => [
                'current_page' => $handoffs->currentPage(),
                'last_page' => $handoffs->lastPage(),
                'per_page' => $handoffs->perPage(),
                'total' => $handoffs->total(),
            ],
        ]);
    }

    /**
     * Resolve several handoffs at once: hands the threads back to the bot.
     * Returns the number actually resolved (scoped to this workspace).
     */
    public function resolve(Request $request, string $handoff)
    {
        return $this->bulkResolve($request->merge(['ids' => [(string) $handoff]]));
    }

    public function bulkResolve(Request $request)
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'max:500'],
            'ids.*' => ['string'],
        ]);

        $workspace = $request->user()->workspace;

        $resolved = Conversation::query()
            ->whereIn('id', $data['ids'])
            ->where('status', 'human')
            ->whereHas('page', fn ($q) => $q->where('workspace_id', $workspace->id))
            ->update(['status' => 'bot']);

        return response()->json(['resolved' => $resolved]);
    }
}
