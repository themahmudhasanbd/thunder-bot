<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesIndex;
use App\Models\Page;
use App\Services\ThunderBot\MetaOAuth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PageConnectController extends Controller
{
    use PaginatesIndex;

    protected function workspace(Request $request)
    {
        return $request->user()->workspace;
    }

    /** Step 1: build the Meta OAuth URL for the logged-in workspace. */
    public function connect(Request $request)
    {
        $workspace = $this->workspace($request);

        $nonce = Str::random(40);
        $state = $nonce.'.'.hash_hmac('sha256', $nonce, (string) config('app.key'));

        Cache::put("tb_oauth:{$nonce}", ['workspace_id' => $workspace->id], now()->addMinutes(15));

        return response()->json(['url' => MetaOAuth::authorizeUrl($state)]);
    }

    /**
     * Step 2: Meta redirects here (public — validated by signed state).
     * Exchange code -> long-lived user token -> pages, then stash under
     * a one-time connect_token and redirect to the dashboard picker.
     */
    public function callback(Request $request)
    {
        $state = (string) $request->query('state', '');
        $code = (string) $request->query('code', '');
        $error = $request->query('error');

        if ($error) {
            return $this->failRedirect('Meta authorization was declined ('.$error.').');
        }

        [$nonce, $sig] = array_pad(explode('.', $state, 2), 2, '');
        if ($nonce === '' || $sig === '' || !hash_equals(hash_hmac('sha256', $nonce, (string) config('app.key')), $sig)) {
            return $this->failRedirect('Invalid connect state.');
        }

        $stored = Cache::pull("tb_oauth:{$nonce}");
        if (!$stored || $code === '') {
            return $this->failRedirect('This connect link has expired — please start again.');
        }

        try {
            $shortToken = MetaOAuth::exchangeCode($code);
            $longToken = MetaOAuth::extendToken($shortToken);
            $pages = MetaOAuth::fetchPages($longToken);
        } catch (\Throwable $e) {
            Log::warning('thunderbot.oauth.callback_failed', ['error' => $e->getMessage()]);

            return $this->failRedirect('Could not finish connecting to Meta. Please try again.');
        }

        $connectToken = Str::random(48);
        Cache::put("tb_connect:{$connectToken}", [
            'workspace_id' => $stored['workspace_id'],
            'user_token' => $longToken,
            'pages' => $pages,
        ], now()->addMinutes(15));

        return redirect()->away('https://bot.thundernexus.com/client/pages?connect='.$connectToken);
    }

    /** Step 3: the dashboard picker reads the cached pages (public). */
    public function pending(Request $request)
    {
        $entry = Cache::get('tb_connect:'.$request->query('connect_token', ''));

        if (!$entry) {
            return response()->json(['message' => 'This connect session has expired. Please start again.'], 410);
        }

        return response()->json(['pages' => $entry['pages']]);
    }

    /** Step 4: finalize — fetch page token, subscribe, push profile. */
    public function store(Request $request)
    {
        $data = $request->validate([
            'page_id' => ['required', 'string'],
            'connect_token' => ['required', 'string'],
        ]);

        $workspace = $this->workspace($request);

        $entry = Cache::pull('tb_connect:'.$data['connect_token']);
        if (!$entry || ($entry['workspace_id'] ?? null) !== $workspace->id) {
            return response()->json(['message' => 'This connect session has expired. Please start again.'], 410);
        }

        $cached = collect($entry['pages'])->firstWhere('page_id', $data['page_id']);
        if (!$cached) {
            return response()->json(['message' => 'Page not found in this connect session.'], 422);
        }

        $existing = Page::where('page_id', $data['page_id'])->first();
        if ($existing && $existing->workspace_id !== $workspace->id) {
            return response()->json(['message' => 'This Page is already connected to another workspace.'], 409);
        }

        // Plan gate: only when this would add a genuinely new page.
        if (!$existing) {
            $pageCheck = app(\App\Services\ThunderBot\PlanLimitService::class)->check($workspace, 'max_pages');
            if (!$pageCheck['allowed']) {
                return response()->json([
                    'message' => 'Page limit exceeded: your plan allows '.$pageCheck['limit'].' Facebook page(s).',
                    'code' => 'plan_limit_exceeded',
                    'metric' => 'max_pages',
                ], 422);
            }
        }

        $userToken = $entry['user_token'];

        // Fetch the page access token with a transient model.
        $probe = new Page(['page_id' => $data['page_id'], 'workspace_id' => $workspace->id]);
        try {
            $tokenData = $probe->messengerClient()->fetchPageToken($userToken);
        } catch (\Throwable $e) {
            Log::warning('thunderbot.pages.token_fetch_failed', ['page_id' => $data['page_id'], 'error' => $e->getMessage()]);

            return response()->json(['message' => 'Could not fetch the Page token from Meta.'], 502);
        }

        $page = Page::updateOrCreate(
            ['page_id' => $data['page_id']],
            [
                'workspace_id' => $workspace->id,
                'name' => $tokenData['name'] ?? $cached['name'],
                'encrypted_token' => Crypt::encryptString($tokenData['page_token']),
                'bot_enabled' => true,
            ]
        );

        $workspace->update(['meta_user_token' => Crypt::encryptString($userToken)]);

        $subscribed = false;
        try {
            $subscribed = $page->messengerClient()->subscribeWebhooks();
        } catch (\Throwable $e) {
            Log::warning('thunderbot.pages.subscribe_failed', ['page_id' => $page->page_id, 'error' => $e->getMessage()]);
        }
        $page->update(['webhook_subscribed' => $subscribed]);

        $this->pushDefaultProfile($page, $workspace);

        return response()->json([
            'page' => $this->pageShape($page),
            'webhook_subscribed' => $subscribed,
            'connected_at' => $page->created_at?->toDateTimeString(),
        ], $page->wasRecentlyCreated ? 201 : 200);
    }

    /** Pages belonging to this workspace. */
    public function index(Request $request)
    {
        $pages = Page::where('workspace_id', $this->workspace($request)->id)
            ->orderBy('created_at')
            ->paginate($this->perPage($request, 25));

        return response()->json([
            'pages' => $pages->getCollection()->map(fn ($p) => $this->pageShape($p))->values(),
            'meta' => [
                'current_page' => $pages->currentPage(),
                'last_page' => $pages->lastPage(),
                'per_page' => $pages->perPage(),
                'total' => $pages->total(),
            ],
        ]);
    }

    /** Enable / disable the bot on a page. */
    public function update(Request $request, Page $page)
    {
        $this->authorizePage($request, $page);

        $data = $request->validate(['bot_enabled' => ['required', 'boolean']]);
        $page->update(['bot_enabled' => $data['bot_enabled']]);

        return response()->json(['page' => $this->pageShape($page)]);
    }

    /** Disconnect a page (best-effort unsubscribe first). */
    public function destroy(Request $request, Page $page)
    {
        $this->authorizePage($request, $page);

        try {
            $page->messengerClient()->unsubscribeWebhooks();
        } catch (\Throwable $e) {
            Log::warning('thunderbot.pages.unsubscribe_failed', ['page_id' => $page->page_id]);
        }

        $page->delete();

        return response()->noContent();
    }

    /**
     * Re-run the webhook subscription for a page (repairs a dropped
     * subscribed_apps subscription). Returns {ok, detail}.
     */
    public function repairWebhook(Request $request, Page $page)
    {
        $this->authorizePage($request, $page);

        $detail = '';
        try {
            $ok = (bool) $page->messengerClient()->subscribeWebhooks();
            $detail = $ok
                ? 'Webhook subscription re-established for subscribed_fields messages, messaging_postbacks, feed.'
                : 'Meta did not confirm the subscription (missing/invalid Page token?).';
        } catch (\Throwable $e) {
            $ok = false;
            $detail = 'Repair failed: '.mb_substr($e->getMessage(), 0, 300);
            Log::warning('thunderbot.pages.repair_failed', [
                'page_id' => $page->page_id,
                'error' => $e->getMessage(),
            ]);
        }

        $page->update(['webhook_subscribed' => $ok]);

        return response()->json([
            'ok' => $ok,
            'detail' => $detail,
            'webhook_subscribed' => $ok,
        ]);
    }

    /** Read the current Messenger profile (get-started, ice breakers, menu). */
    public function showProfile(Request $request, Page $page)
    {
        $this->authorizePage($request, $page);

        try {
            $raw = $page->messengerClient()->getMessengerProfile();
        } catch (\Throwable $e) {
            Log::warning('thunderbot.pages.profile_read_failed', ['page_id' => $page->page_id]);

            return response()->json(['profile' => ['ice_breakers' => [], 'get_started' => true, 'persistent_menu' => []]]);
        }

        return response()->json(['profile' => $this->profileShape($raw)]);
    }

    /** Push ice breakers + persistent menu to Meta. */
    public function updateProfile(Request $request, Page $page)
    {
        $this->authorizePage($request, $page);

        $data = $request->validate([
            'ice_breakers' => ['nullable', 'array', 'max:4'],
            'ice_breakers.*.question' => ['required_with:ice_breakers', 'string', 'max:80'],
            'ice_breakers.*.payload' => ['required_with:ice_breakers', 'string', 'max:1000'],
            'get_started' => ['sometimes', 'boolean'],
            'persistent_menu' => ['nullable', 'array', 'max:3'],
            'persistent_menu.*.title' => ['required_with:persistent_menu', 'string', 'max:30'],
            'persistent_menu.*.payload' => ['required_with:persistent_menu', 'string', 'max:1000'],
        ]);

        try {
            $page->messengerClient()->updateMessengerProfile([
                'ice_breakers' => array_map(
                    fn ($b) => ['question' => $b['question'], 'payload' => $b['payload']],
                    $data['ice_breakers'] ?? []
                ),
                'persistent_menu' => array_map(
                    fn ($m) => ['title' => $m['title'], 'payload' => $m['payload']],
                    $data['persistent_menu'] ?? []
                ),
            ]);
        } catch (\Throwable $e) {
            Log::warning('thunderbot.pages.profile_push_failed', ['page_id' => $page->page_id, 'error' => $e->getMessage()]);

            return response()->json(['message' => 'Meta rejected the profile update: '.$e->getMessage()], 502);
        }

        return response()->json(['ok' => true]);
    }

    protected function authorizePage(Request $request, Page $page): void
    {
        if ($page->workspace_id !== $this->workspace($request)->id) {
            abort(403, 'Forbidden.');
        }
    }

    protected function pageShape(Page $page): array
    {
        return [
            'id' => $page->id,
            'page_id' => $page->page_id,
            'name' => $page->name,
            'bot_enabled' => (bool) $page->bot_enabled,
            'webhook_subscribed' => (bool) $page->webhook_subscribed,
            'created_at' => $page->created_at?->toDateTimeString(),
        ];
    }

    protected function profileShape(array $raw): array
    {
        $menu = [];
        foreach ($raw['persistent_menu'][0]['call_to_actions'] ?? [] as $action) {
            if (($action['type'] ?? '') === 'postback') {
                $menu[] = ['title' => $action['title'] ?? '', 'payload' => $action['payload'] ?? ''];
            }
        }

        // NOTE: unlike persistent_menu, the ice_breakers GET shape is a flat
        // [{question, payload}] array (the locale/call_to_actions nesting is
        // only used on write). Verified against the live Graph API.
        $breakers = [];
        foreach ($raw['ice_breakers'] ?? [] as $action) {
            if (is_array($action)) {
                $breakers[] = ['question' => $action['question'] ?? '', 'payload' => $action['payload'] ?? ''];
            }
        }

        return [
            'ice_breakers' => $breakers,
            'get_started' => isset($raw['get_started']),
            'persistent_menu' => $menu,
        ];
    }

    protected function pushDefaultProfile(Page $page, $workspace): void
    {
        try {
            $business = $workspace->setting('business_name') ?? $workspace->name;
            $page->messengerClient()->updateMessengerProfile([
                'ice_breakers' => [
                    ['question' => 'Shop products', 'payload' => 'browse'],
                    ['question' => 'Track my order', 'payload' => 'track_order'],
                    ['question' => 'Talk to a human', 'payload' => 'human_handoff'],
                ],
                'persistent_menu' => [
                    ['title' => 'Shop', 'payload' => 'browse'],
                    ['title' => 'Track order', 'payload' => 'track_order'],
                    ['title' => 'Talk to human', 'payload' => 'human_handoff'],
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('thunderbot.pages.default_profile_failed', ['page_id' => $page->page_id]);
        }
    }

    protected function failRedirect(string $reason)
    {
        return redirect()->away(
            'https://bot.thundernexus.com/client/pages?connect_error='.urlencode($reason)
        );
    }
}
