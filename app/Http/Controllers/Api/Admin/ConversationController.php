<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesIndex;
use App\Models\Conversation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ConversationController extends Controller
{
    use PaginatesIndex;

    public function index(Request $request)
    {
        $query = Conversation::with(['page:id,page_id,name,workspace_id'])
            ->orderByDesc('last_message_at');

        if ($request->filled('workspace_id')) {
            $query->whereHas('page', fn ($q) => $q->where('workspace_id', $request->string('workspace_id')));
        }

        if ($request->filled('page_id')) {
            $query->where('page_id', $request->string('page_id'));
        }

        if ($request->boolean('has_handoff')) {
            $query->whereNotNull('handoff_notes');
        }

        // ?status=open|closed — open = bot is handling, closed = handed off to a human.
        if (in_array($request->query('status'), ['open', 'closed'], true)) {
            $query->where('status', $request->query('status') === 'open' ? 'bot' : 'human');
        }

        // ?search= matches the PSID or any message text in the thread.
        if ($request->filled('search')) {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $request->query('search')).'%';
            $query->where(function ($q) use ($like) {
                $q->where('psid', 'like', $like)
                    ->orWhereHas('messages', fn ($mq) => $mq->where('body', 'like', $like));
            });
        }

        return response()->json($query->paginate($this->perPage($request, 20)));
    }

    public function show(Conversation $conversation)
    {
        $conversation->load(['messages', 'page:id,page_id,name,workspace_id']);

        return response()->json(['conversation' => $conversation]);
    }

    /**
     * Admin manual reply — same suppression gate as the bot. The response
     * reports suppression instead of throwing.
     */
    public function reply(Request $request, Conversation $conversation)
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:2000']]);

        try {
            $result = $conversation->page->messengerClient()
                ->setConversation($conversation)
                ->sendText($conversation->psid, $data['text']);
        } catch (\Throwable $e) {
            Log::warning('thunderbot.admin_reply.failed', [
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
            'payload' => ['via' => 'send_api', 'kind' => 'admin_reply'],
        ]);
        $conversation->update(['last_message_at' => now()]);

        return response()->json(['message' => $message]);
    }
}
