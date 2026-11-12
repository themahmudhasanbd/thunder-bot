<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Page;
use App\Services\ThunderBot\AiProvider;
use App\Services\ThunderBot\ThunderBotBrain;
use Illuminate\Http\Request;

/**
 * Zero-persistence sandbox: the client previews the bot's reply for the
 * current catalog/persona/FAQ state. Runs the real brain in test mode —
 * nothing is stored, nothing is sent. No connected Facebook page is
 * required: the brain only needs the workspace's product source.
 */
class PlaygroundController extends Controller
{
    public function chat(Request $request, AiProvider $ai)
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:4000'],
            'history' => ['sometimes', 'array', 'max:20'],
            'history.*.role' => ['required_with:history', 'in:user,assistant'],
            'history.*.content' => ['required_with:history', 'string', 'max:4000'],
        ]);

        $workspace = $request->user()->workspace;
        $workspace->loadMissing('productSources');

        if ($workspace->productSources->isEmpty()) {
            return response()->json(['message' => 'Connect a product source before using the playground.'], 422);
        }

        // Transient conversation: never persisted. The page relation only
        // exists so the brain can resolve the workspace's product source
        // through it; when no page is connected yet we use a stub.
        $page = $workspace->pages()->first() ?? new Page(['workspace_id' => $workspace->id]);
        $page->setRelation('workspace', $workspace);

        $conversation = new Conversation([
            'page_id' => $page->id,
            'psid' => 'playground',
            'status' => 'bot',
        ]);
        $conversation->setRelation('page', $page);

        $brain = new ThunderBotBrain($ai);
        $out = $brain->simulate($conversation, $data['message'], $data['history'] ?? []);

        $workspace->updateSettings(['playground_tested_at' => now()->toDateTimeString()]);

        return response()->json([
            'reply' => $out['reply'],
            'tool_calls' => $out['tools_used'],
        ]);
    }
}
