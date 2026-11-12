<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesIndex;
use App\Jobs\ProcessBroadcast;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\Page;
use Illuminate\Http\Request;

class BroadcastController extends Controller
{
    use PaginatesIndex;

    public function index(Request $request)
    {
        $workspace = $request->user()->workspace;

        $broadcasts = Broadcast::where('workspace_id', $workspace->id)
            ->with('page:id,name')
            ->latest()
            ->paginate($this->perPage($request));

        return response()->json($broadcasts);
    }

    /** How many conversations a segment would reach right now. */
    public function preview(Request $request)
    {
        $data = $request->validate([
            'page_id' => ['required', 'string'],
            'segment' => ['required', 'in:'.implode(',', Broadcast::SEGMENTS)],
        ]);

        $workspace = $request->user()->workspace;
        $page = Page::where('workspace_id', $workspace->id)->findOrFail($data['page_id']);

        $probe = new Broadcast([
            'workspace_id' => $workspace->id,
            'page_id' => $page->id,
            'segment' => $data['segment'],
        ]);

        return response()->json([
            'reachable_count' => $probe->recipientConversations()->count(),
            'segment' => $data['segment'],
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'page_id' => ['required', 'string'],
            'segment' => ['required', 'in:'.implode(',', Broadcast::SEGMENTS)],
            'message' => ['required', 'string', 'max:2000'],
            'scheduled_at' => ['nullable', 'date', 'after:now'],
        ]);

        $workspace = $request->user()->workspace;
        $page = Page::where('workspace_id', $workspace->id)->findOrFail($data['page_id']);

        if (! $page->bot_enabled) {
            return response()->json(['message' => 'The bot is disabled on this Page.'], 422);
        }

        // Per-page daily cap: count today's actually-sent recipients.
        // Note: broadcasts only reach conversations inside Meta's 24-hour
        // messaging window — the cap counts messages really sent, so a
        // large segment may consume less than its size.
        $cap = max(10, min(100000, (int) $workspace->setting('broadcast_daily_cap', 1000)));
        $sentToday = BroadcastRecipient::where('status', 'sent')
            ->whereDate('sent_at', today())
            ->whereHas('broadcast', fn ($q) => $q->where('page_id', $page->id))
            ->count();

        if ($sentToday >= $cap) {
            return response()->json([
                'message' => "Daily broadcast cap reached for this Page ({$sentToday} of {$cap} sent today). "
                    .'Try again tomorrow. Note: broadcasts only reach customers inside Meta\'s 24-hour '
                    .'messaging window — the cap counts messages actually sent.',
                'code' => 'broadcast_cap_reached',
                'sent_today' => $sentToday,
                'daily_cap' => $cap,
            ], 422);
        }

        $scheduledAt = isset($data['scheduled_at'])
            ? \Carbon\Carbon::parse($data['scheduled_at'])
            : null;

        $broadcast = Broadcast::create([
            'workspace_id' => $workspace->id,
            'page_id' => $page->id,
            'name' => $data['name'],
            'message' => $data['message'],
            'segment' => $data['segment'],
            'status' => $scheduledAt ? 'scheduled' : 'sending',
            'scheduled_at' => $scheduledAt,
        ]);

        $job = ProcessBroadcast::dispatch($broadcast->id);
        if ($scheduledAt) {
            $job->delay($scheduledAt);
        }

        return response()->json(['broadcast' => $broadcast->fresh()->load('page:id,name')], 201);
    }

    public function show(Request $request, Broadcast $broadcast)
    {
        $this->authorizeBroadcast($request, $broadcast);
        $broadcast->load('page:id,name');

        $recent = $broadcast->recipients()
            ->latest()
            ->limit(50)
            ->get(['id', 'psid', 'status', 'error', 'sent_at', 'created_at']);

        return response()->json([
            'broadcast' => $broadcast,
            'recent_recipients' => $recent,
        ]);
    }

    public function cancel(Request $request, Broadcast $broadcast)
    {
        $this->authorizeBroadcast($request, $broadcast);

        if (in_array($broadcast->status, ['scheduled', 'sending'], true)) {
            $broadcast->update(['status' => 'cancelled']);
        }

        return response()->json(['broadcast' => $broadcast->fresh()]);
    }

    protected function authorizeBroadcast(Request $request, Broadcast $broadcast): void
    {
        $workspaceId = $request->user()->workspace->id;
        if ((string) $broadcast->workspace_id !== (string) $workspaceId) {
            abort(404);
        }
    }
}
