<?php

namespace App\Services\ThunderBot;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Meta OAuth helpers for the page-connect flow.
 * App credentials come from config/messenger.php (MESSENGER_APP_ID/SECRET).
 */
class MetaOAuth
{
    public static function redirectUri(): string
    {
        return (string) config(
            'messenger.oauth_redirect_uri',
            'https://bot.thundernexus.com/api/client/pages/callback'
        );
    }

    public static function authorizeUrl(string $state): string
    {
        $version = (string) config('messenger.graph_version', 'v25.0');
        $params = http_build_query([
            'client_id' => config('messenger.app_id'),
            'redirect_uri' => static::redirectUri(),
            'scope' => 'pages_messaging,pages_manage_metadata,pages_read_engagement',
            'state' => $state,
            'response_type' => 'code',
        ]);

        return "https://www.facebook.com/{$version}/dialog/oauth?{$params}";
    }

    protected static function graphBase(): string
    {
        return 'https://graph.facebook.com/'.config('messenger.graph_version', 'v25.0');
    }

    /** Exchange the OAuth code for a short-lived user token. */
    public static function exchangeCode(string $code): string
    {
        $response = Http::timeout(20)->get(static::graphBase().'/oauth/access_token', [
            'client_id' => config('messenger.app_id'),
            'client_secret' => config('messenger.app_secret'),
            'redirect_uri' => static::redirectUri(),
            'code' => $code,
        ]);

        if ($response->failed() || empty($response->json('access_token'))) {
            Log::warning('thunderbot.oauth.code_exchange_failed', [
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 500),
            ]);
            throw new \RuntimeException('Could not exchange the authorization code with Meta.');
        }

        return $response->json('access_token');
    }

    /** Extend a short-lived user token to a long-lived (~60 day) one. */
    public static function extendToken(string $shortToken): string
    {
        $response = Http::timeout(20)->get(static::graphBase().'/oauth/access_token', [
            'grant_type' => 'fb_exchange_token',
            'client_id' => config('messenger.app_id'),
            'client_secret' => config('messenger.app_secret'),
            'fb_exchange_token' => $shortToken,
        ]);

        if ($response->failed() || empty($response->json('access_token'))) {
            Log::warning('thunderbot.oauth.extend_failed', ['status' => $response->status()]);
            throw new \RuntimeException('Could not extend the Meta user token.');
        }

        return $response->json('access_token');
    }

    /**
     * Pages the user manages: [['page_id' => ..., 'name' => ...]].
     */
    public static function fetchPages(string $userToken): array
    {
        $response = Http::timeout(20)->get(static::graphBase().'/me/accounts', [
            'fields' => 'id,name',
            'limit' => 100,
            'access_token' => $userToken,
        ]);

        if ($response->failed()) {
            Log::warning('thunderbot.oauth.accounts_failed', ['status' => $response->status()]);
            throw new \RuntimeException('Could not list your Facebook Pages from Meta.');
        }

        return collect($response->json('data', []))
            ->map(fn ($p) => ['page_id' => (string) ($p['id'] ?? ''), 'name' => (string) ($p['name'] ?? '')])
            ->filter(fn ($p) => $p['page_id'] !== '')
            ->values()
            ->all();
    }
}
