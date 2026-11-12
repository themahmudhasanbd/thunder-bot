<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesIndex;
use App\Models\BillingAuditLog;
use Illuminate\Http\Request;

class BillingAuditController extends Controller
{
    use PaginatesIndex;

    public function index(Request $request)
    {
        $data = $request->validate([
            'workspace_id' => ['nullable', 'uuid', 'exists:workspaces,id'],
            'action' => ['nullable', 'string', 'max:64'],
        ]);

        $query = BillingAuditLog::with(['workspace:id,name', 'actor:id,name'])
            ->orderByDesc('created_at');

        if (!empty($data['workspace_id'])) {
            $query->where('workspace_id', $data['workspace_id']);
        }
        if (!empty($data['action'])) {
            $query->where('action', $data['action']);
        }

        $page = $query->paginate($this->perPage($request, 25));

        return response()->json([
            'logs' => $page->getCollection()->map(fn (BillingAuditLog $l) => [
                'id' => $l->id,
                'workspace' => $l->workspace ? ['id' => $l->workspace->id, 'name' => $l->workspace->name] : null,
                'actor' => $l->actor ? ['id' => $l->actor->id, 'name' => $l->actor->name] : null,
                'actor_type' => $l->actor_type,
                'action' => $l->action,
                'before' => $l->before,
                'after' => $l->after,
                'created_at' => $l->created_at?->toDateTimeString(),
            ])->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }
}
