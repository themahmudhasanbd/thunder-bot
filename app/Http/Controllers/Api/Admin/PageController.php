<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesIndex;
use App\Models\Page;
use App\Models\Workspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

class PageController extends Controller
{
    use PaginatesIndex;

    private function shape(Page $page): array
    {
        return [
            'id' => $page->id,
            'workspace_id' => $page->workspace_id,
            'page_id' => $page->page_id,
            'name' => $page->name,
            'bot_enabled' => $page->bot_enabled,
            'webhook_subscribed' => $page->webhook_subscribed,
            'has_token' => !empty($page->encrypted_token),
            'created_at' => $page->created_at,
            'updated_at' => $page->updated_at,
        ];
    }

    public function index(Request $request, Workspace $workspace)
    {
        $pages = $workspace->pages()->orderBy('created_at', 'desc')->paginate($this->perPage($request, 15));

        $pages->getCollection()->transform(fn ($p) => $this->shape($p));

        return response()->json($pages);
    }

    public function store(Request $request, Workspace $workspace)
    {
        $data = $request->validate([
            'page_id' => ['required', 'string', 'max:255', 'unique:pages,page_id'],
            'name' => ['nullable', 'string', 'max:255'],
            'page_token' => ['required', 'string'],
            'bot_enabled' => ['sometimes', 'boolean'],
        ]);

        // Direct-token path: verify the token against the Graph API before
        // storing anything. A typo'd, expired, or wrong-page token must fail
        // here — not silently at first send time.
        $check = $this->checkDirectToken($data['page_id'], $data['page_token']);
        if (isset($check['response'])) {
            return $check['response'];
        }
        $info = $check['info'];

        $page = $workspace->pages()->create([
            'page_id' => $data['page_id'],
            'name' => $data['name'] ?? $info['name'],
            'encrypted_token' => Crypt::encryptString($data['page_token']),
            'bot_enabled' => $data['bot_enabled'] ?? true,
        ]);

        // Same webhook subscription step as the OAuth flow (best-effort).
        $subscribed = false;
        try {
            $subscribed = $page->messengerClient()->subscribeWebhooks();
        } catch (\Throwable $e) {
            Log::warning('thunderbot.pages.subscribe_failed', ['page_id' => $page->page_id, 'error' => $e->getMessage()]);
        }
        $page->update(['webhook_subscribed' => $subscribed]);

        return response()->json(['page' => $this->shape($page->fresh())], 201);
    }

    public function show(Workspace $workspace, Page $page)
    {
        $this->guardWorkspace($workspace, $page);

        return response()->json(['page' => $this->shape($page)]);
    }

    public function update(Request $request, Workspace $workspace, Page $page)
    {
        $this->guardWorkspace($workspace, $page);

        $data = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'page_token' => ['sometimes', 'string'],
            'bot_enabled' => ['sometimes', 'boolean'],
            'webhook_subscribed' => ['sometimes', 'boolean'],
        ]);

        $attributes = [];
        if (array_key_exists('name', $data)) {
            $attributes['name'] = $data['name'];
        }
        if (array_key_exists('bot_enabled', $data)) {
            $attributes['bot_enabled'] = $data['bot_enabled'];
        }
        if (array_key_exists('webhook_subscribed', $data)) {
            $attributes['webhook_subscribed'] = $data['webhook_subscribed'];
        }
        if (!empty($data['page_token'])) {
            // Re-validate on rotation: a bad token must not replace a good one.
            $check = $this->checkDirectToken($page->page_id, $data['page_token']);
            if (isset($check['response'])) {
                return $check['response'];
            }
            $attributes['encrypted_token'] = Crypt::encryptString($data['page_token']);
        }

        $page->update($attributes);

        return response()->json(['page' => $this->shape($page->fresh())]);
    }

    public function destroy(Workspace $workspace, Page $page)
    {
        $this->guardWorkspace($workspace, $page);

        $page->delete();

        return response()->noContent();
    }

    /**
     * Validate a directly-supplied page token against the Graph API.
     * Returns ['info' => [...]] on success, or ['response' => JsonResponse]
     * (422) when the token is invalid or belongs to a different page.
     */
    private function checkDirectToken(string $pageId, string $token): array
    {
        $probe = new Page(['page_id' => $pageId]);

        try {
            $info = $probe->messengerClient()->validatePageToken($token);
        } catch (\Throwable $e) {
            return ['response' => response()->json([
                'message' => 'The page token is invalid or expired.',
                'errors' => ['page_token' => ['The page token is invalid or expired.']],
            ], 422)];
        }

        if (($info['id'] ?? null) !== $pageId) {
            return ['response' => response()->json([
                'message' => 'The page token belongs to a different Page.',
                'errors' => ['page_token' => ['The page token does not match this page_id.']],
            ], 422)];
        }

        return ['info' => $info];
    }

    private function guardWorkspace(Workspace $workspace, Page $page): void
    {
        if ($page->workspace_id !== $workspace->id) {
            abort(404);
        }
    }
}
