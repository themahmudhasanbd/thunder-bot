<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesIndex;
use App\Models\Conversation;
use Illuminate\Http\Request;

/** Conversations the bot handed off to a human agent. */
class HandoffController extends Controller
{
    use PaginatesIndex;

    public function index(Request $request)
    {
        $query = Conversation::with(['page:id,page_id,name,workspace_id'])
            ->whereNotNull('handoff_notes')
            ->orderByDesc('updated_at');

        if ($request->filled('workspace_id')) {
            $query->whereHas('page', fn ($q) => $q->where('workspace_id', $request->string('workspace_id')));
        }

        return response()->json($query->paginate($this->perPage($request)));
    }
}
