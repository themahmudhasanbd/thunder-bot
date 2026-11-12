<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesIndex;
use App\Models\Conversation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Services\ThunderBot\PortalQueryService;

class ConversationController extends Controller
{
    use PaginatesIndex;

    public function index(Request $request)
    {
        $conversations = PortalQueryService::conversations($request->user()->workspace->id, [
            'channel' => $request->query('channel'),
            'status' => $request->query('status'),
            'search' => $request->query('search'),
            'page' => $request->query('page'),
            'per_page' => $request->query('per_page'),
        ]);

        return response()->json([
            'data' => $conversations->getCollection()->map(fn ($c) => PortalQueryService::conversationListRow($c))->values(),
            'meta' => [
                'current_page' => $conversations->currentPage(),
                'last_page' => $conversations->lastPage(),
                'per_page' => $conversations->perPage(),
                'total' => $conversations->total(),
            ],
        ]);
    }

    public function show(Request $request, Conversation $conversation)
    {
        $this->authorizeConversation($request, $conversation);

        $conversation->load(['page', 'messages' => fn ($q) => $q->oldest()]);

        return response()->json([
            'conversation' => PortalQueryService::conversationDetailRow($conversation),
        ]);
    }

    /** Opt in/out a conversation manually. */
    public function update(Request $request, Conversation $conversation)
    {
        $this->authorizeConversation($request, $conversation);

        $data = $request->validate(['opted_out' => ['required', 'boolean']]);
        $conversation->update(['opted_out' => $data['opted_out']]);

        return response()->json(['opted_out' => (bool) $conversation->opted_out]);
    }

    /**
     * Send a manual reply from the store. Goes through the same 24h /
     * opt-out suppression gate as the bot (Messenger policy applies to
     * humans too) — the response tells the UI when it was suppressed.
     */
    public function reply(Request $request, Conversation $conversation)
    {
        $this->authorizeConversation($request, $conversation);

        $data = $request->validate(['text' => ['required', 'string', 'max:2000']]);

        try {
            $result = $conversation->page->messengerClient()
                ->setConversation($conversation)
                ->sendText($conversation->psid, $data['text']);
        } catch (\Throwable $e) {
            Log::warning('thunderbot.manual_reply.failed', [
                'conversation_id' => $conversation->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['message' => 'Send failed: '.$e->getMessage()], 502);
        }

        if (($result['suppressed'] ?? false) === true) {
            return response()->json([
                'message' => null,
                'suppressed' => $result['reason'] ?? 'unknown',
            ]);
        }

        $message = $conversation->messages()->create([
            'direction' => 'out',
            'sender' => 'page',
            'body' => $data['text'],
            'payload' => ['via' => 'send_api', 'kind' => 'manual_reply'],
        ]);
        $conversation->update(['last_message_at' => now()]);

        return response()->json(['message' => [
            'id' => $message->id,
            'direction' => 'out',
            'sender' => 'page',
            'body' => $message->body,
            'created_at' => $message->created_at?->toDateTimeString(),
        ]]);
    }

    protected function authorizeConversation(Request $request, Conversation $conversation): void
    {
        if ($conversation->page->workspace_id !== $request->user()->workspace->id) {
            abort(403, 'Forbidden.');
        }
    }
}
