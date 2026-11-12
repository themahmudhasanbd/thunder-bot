<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesIndex;
use App\Models\Workspace;
use Illuminate\Http\Request;

class WorkspaceController extends Controller
{
    use PaginatesIndex;

    public function index(Request $request)
    {
        $workspaces = Workspace::withCount(['pages', 'productSources'])
            ->orderBy('created_at', 'desc')
            ->paginate($this->perPage($request, 15));

        return response()->json($workspaces);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', 'alpha_dash', 'unique:workspaces,slug'],
        ]);

        $workspace = Workspace::create($data);

        return response()->json(['workspace' => $workspace], 201);
    }

    public function show(Workspace $workspace)
    {
        $workspace->load(['pages', 'productSources']);

        return response()->json([
            'workspace' => [
                'id' => $workspace->id,
                'name' => $workspace->name,
                'slug' => $workspace->slug,
                'created_at' => $workspace->created_at,
                'pages' => $workspace->pages->map(fn ($p) => [
                    'id' => $p->id,
                    'page_id' => $p->page_id,
                    'name' => $p->name,
                    'bot_enabled' => $p->bot_enabled,
                    'webhook_subscribed' => $p->webhook_subscribed,
                    'has_token' => !empty($p->encrypted_token),
                ]),
                'product_sources' => $workspace->productSources->map(fn ($s) => [
                    'id' => $s->id,
                    'name' => $s->name,
                    'type' => $s->type,
                ]),
            ],
        ]);
    }

    public function update(Request $request, Workspace $workspace)
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'slug' => ['sometimes', 'string', 'max:255', 'alpha_dash', 'unique:workspaces,slug,'.$workspace->id],
        ]);

        $workspace->update($data);

        return response()->json(['workspace' => $workspace->fresh()]);
    }

    public function destroy(Workspace $workspace)
    {
        $workspace->delete();

        return response()->noContent();
    }
}
