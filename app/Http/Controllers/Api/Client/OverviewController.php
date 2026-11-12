<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Page;
use App\Models\ProductSource;
use Illuminate\Http\Request;

class OverviewController extends Controller
{
    public function show(Request $request)
    {
        $workspaceId = $request->user()->workspace_id;

        $pageIds = Page::where('workspace_id', $workspaceId)->pluck('id');
        $conversationIds = Conversation::whereIn('page_id', $pageIds)->pluck('id');

        $source = ProductSource::where('workspace_id', $workspaceId)
            ->first(['id', 'name', 'type']);

        return response()->json([
            'conversations_count' => $conversationIds->count(),
            'messages_count' => Message::whereIn('conversation_id', $conversationIds)->count(),
            'handoffs_count' => Conversation::whereIn('id', $conversationIds)
                ->whereNotNull('handoff_notes')->count(),
            'product_source' => $source ? [
                'id' => $source->id,
                'name' => $source->name,
                'type' => $source->type,
            ] : null,
        ]);
    }
}
