<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class OnboardingController extends Controller
{
    public function show(Request $request)
    {
        $workspace = $request->user()->workspace->load(['pages', 'productSources']);

        $source = $workspace->productSources->first();
        $catalog = $source?->config['catalog'] ?? [];
        $hasPersona = !empty($source?->bot_persona);
        $hasFaq = !empty($source?->knowledge_base);

        $steps = [
            [
                'key' => 'ai_gateway',
                'label' => 'AI gateway online',
                'done' => $this->aiGatewayReachable(),
            ],
            [
                'key' => 'connect_page',
                'label' => 'Connect your Facebook Page',
                'done' => $workspace->pages->isNotEmpty(),
            ],
            [
                'key' => 'add_products',
                'label' => 'Add products to your catalog',
                'done' => count($catalog) > 0,
            ],
            [
                'key' => 'persona_faq',
                'label' => 'Set a bot persona or add FAQs',
                'done' => $hasPersona || $hasFaq,
            ],
            [
                'key' => 'playground',
                'label' => 'Test the bot in the playground',
                'done' => !empty($workspace->setting('playground_tested_at')),
            ],
            [
                'key' => 'go_live',
                'label' => 'Enable the bot on your Page',
                'done' => $workspace->pages->contains(fn ($p) => $p->bot_enabled),
            ],
        ];

        $completed = collect($steps)->where('done', true)->count();

        return response()->json([
            'steps' => $steps,
            'completed' => $completed,
            'total' => count($steps),
        ]);
    }

    /**
     * Probe the AI gateway (OmniRoute) so the checklist reflects whether
     * the bot's brain is actually reachable. Never throws; a slow or dead
     * gateway just marks the step incomplete.
     */
    protected function aiGatewayReachable(): bool
    {
        $key = (string) config('messenger.ai_key', '');
        $baseUrl = rtrim((string) config('messenger.ai_base_url', ''), '/');

        if ($key === '' || $baseUrl === '') {
            return false;
        }

        try {
            return Http::timeout(5)
                ->withHeaders(['Authorization' => 'Bearer '.$key])
                ->get($baseUrl.'/models')
                ->successful();
        } catch (\Throwable $e) {
            return false;
        }
    }
}
