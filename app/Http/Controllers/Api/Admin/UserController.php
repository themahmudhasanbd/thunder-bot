<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesIndex;
use App\Models\ProductSource;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    use PaginatesIndex;

    public function index(Request $request)
    {
        $users = User::with('workspace')->orderByDesc('created_at')->paginate($this->perPage($request));

        return response()->json([
            'data' => $users->getCollection()->map(fn ($u) => array_merge(
                $u->toDashboardArray(),
                ['workspace' => $u->workspace ? ['id' => $u->workspace->id, 'name' => $u->workspace->name] : null]
            ))->values(),
            'meta' => [
                'current_page' => $users->currentPage(),
                'last_page' => $users->lastPage(),
                'per_page' => $users->perPage(),
                'total' => $users->total(),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'role' => ['required', Rule::in(['admin', 'client'])],
            'workspace_name' => ['nullable', 'string', 'max:255'],
        ]);

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
            'role' => $data['role'],
            'is_active' => true,
        ]);

        $workspace = null;
        if ($data['role'] === 'client') {
            $workspace = Workspace::create([
                'name' => $data['workspace_name'] ?: $data['name']."'s Store",
                'slug' => $this->uniqueSlug($data['workspace_name'] ?: $data['name']),
            ]);

            ProductSource::create([
                'workspace_id' => $workspace->id,
                'name' => $workspace->name.' Catalog',
                'type' => 'manual',
                'config' => ['catalog' => []],
                'knowledge_base' => [],
            ]);

            $user->update(['workspace_id' => $workspace->id]);
        }

        return response()->json([
            'user' => $user->fresh()->toDashboardArray(),
            'workspace' => $workspace ? ['id' => $workspace->id, 'name' => $workspace->name] : null,
        ], 201);
    }

    public function update(Request $request, User $user)
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['sometimes', 'string', 'min:8'],
            'role' => ['sometimes', Rule::in(['admin', 'client'])],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $user->update($data);

        // Promoting to client without a workspace → provision one.
        if (($data['role'] ?? null) === 'client' && !$user->workspace_id) {
            $workspace = Workspace::create([
                'name' => $user->name."'s Store",
                'slug' => $this->uniqueSlug($user->name),
            ]);
            ProductSource::create([
                'workspace_id' => $workspace->id,
                'name' => $workspace->name.' Catalog',
                'type' => 'manual',
                'config' => ['catalog' => []],
                'knowledge_base' => [],
            ]);
            $user->update(['workspace_id' => $workspace->id]);
        }

        return response()->json(['user' => $user->fresh()->toDashboardArray()]);
    }

    protected function uniqueSlug(string $name): string
    {
        $base = Str::slug(mb_substr($name, 0, 60)) ?: 'store';
        $slug = $base;
        $i = 2;
        while (Workspace::where('slug', $slug)->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }
}
