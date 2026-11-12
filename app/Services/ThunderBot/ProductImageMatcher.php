<?php

namespace App\Services\ThunderBot;

use App\Models\ProductImageMatch;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Matches a customer-sent photo against the workspace catalog using the
 * vision model behind Boss's OmniRoute gateway.
 *
 * Two-stage pipeline (keeps catalog size unbounded):
 *   1. describe() — vision describes the product in the photo
 *   2. catalog text search on the description → 0 / 1 / N candidates
 *   3. disambiguate() — only when N > 1: vision picks the best candidate
 */
class ProductImageMatcher
{
    /** Workspace of the match currently being processed (set in match()). */
    protected ?\App\Models\Workspace $workspace = null;

    public function match(ProductImageMatch $match, string $imageDataUrl): void
    {
        $workspace = $match->workspace;
        $this->workspace = $workspace;
        $source = $workspace?->productSources->first();

        if (! $source) {
            $match->update(['status' => 'failed', 'error' => 'no product source configured']);

            return;
        }

        $described = $this->describe($imageDataUrl);
        $description = $described['description'] ?? '';
        $match->update(['vision_description' => $description]);
        $this->logVisionUsage($match, $described['_vision'] ?? []);

        if ($description === '') {
            $match->update(['status' => 'no_match']);

            return;
        }

        $adapter = ProductSourceRegistry::adapterFor($source);
        if (! $adapter) {
            $match->update(['status' => 'failed', 'error' => 'no catalog adapter']);

            return;
        }

        $result = $adapter->searchProducts($description, 8);
        $candidates = $result['products'] ?? [];

        if (count($candidates) === 0) {
            $match->update(['status' => 'no_match']);

            return;
        }

        if (count($candidates) === 1) {
            $match->update([
                'status' => 'matched',
                'matched_product' => $candidates[0],
                'confidence' => 0.75,
            ]);

            return;
        }

        $pick = $this->disambiguate($imageDataUrl, $candidates);
        $this->logVisionUsage($match, $this->lastVisionUsage);
        $pickedId = $pick['product_id'] ?? null;

        $validIds = array_column($candidates, 'id');
        if ($pickedId && in_array($pickedId, $validIds, true)) {
            $product = collect($candidates)->firstWhere('id', $pickedId);
            $match->update([
                'status' => 'matched',
                'matched_product' => $product,
                'confidence' => (float) ($pick['confidence'] ?? 0.6),
            ]);

            return;
        }

        $match->update(['status' => 'no_match']);
    }

    /**
     * Ask vision to describe the main product in the photo.
     * Returns ['description' => string, 'attributes' => string[]].
     */
    public function describe(string $imageDataUrl): array
    {
        $vision = $this->visionChat([
            [
                'role' => 'user',
                'content' => [
                    ['type' => 'text', 'text' =>
                        'Describe the main product in this photo in one short search phrase '.
                        '(e.g. "black leather wallet", "blue denim jacket"). '.
                        'Reply with ONLY valid JSON: {"description": "...", "attributes": ["..."]}. '.
                        'If no product is visible, reply {"description": "", "attributes": []}.'],
                    ['type' => 'image_url', 'image_url' => ['url' => $imageDataUrl]],
                ],
            ],
        ]);

        $data = $this->extractJson((string) ($vision['text'] ?? ''));

        return [
            'description' => (string) ($data['description'] ?? ''),
            'attributes' => array_values(array_filter((array) ($data['attributes'] ?? []), 'is_string')),
            '_vision' => ['usage' => $vision['usage'] ?? null, 'model' => $vision['model'] ?? null],
        ];
    }

    /**
     * Ask vision to pick the best catalog candidate for the photo.
     * Returns ['product_id' => ?string, 'confidence' => float].
     */
    public function disambiguate(string $imageDataUrl, array $candidates): array
    {
        $list = array_map(fn (array $p) => [
            'id' => $p['id'] ?? null,
            'name' => $p['name'] ?? '',
            'price' => $p['price'] ?? null,
            'category' => $p['category'] ?? '',
        ], $candidates);

        $vision = $this->visionChat([
            [
                'role' => 'user',
                'content' => [
                    ['type' => 'text', 'text' =>
                        'A customer sent this photo of a product. Which catalog item matches it best? '.
                        'Catalog: '.json_encode($list).' '.
                        'Reply with ONLY valid JSON: {"product_id": "<id or null>", "confidence": 0.0-1.0}.'],
                    ['type' => 'image_url', 'image_url' => ['url' => $imageDataUrl]],
                ],
            ],
        ]);

        $data = $this->extractJson((string) ($vision['text'] ?? ''));

        $this->lastVisionUsage = ['usage' => $vision['usage'] ?? null, 'model' => $vision['model'] ?? null];

        return [
            'product_id' => isset($data['product_id']) && $data['product_id'] !== null
                ? (string) $data['product_id']
                : null,
            'confidence' => (float) ($data['confidence'] ?? 0.5),
        ];
    }

    protected function visionChat(array $messages): array
    {
        $key = (string) config('messenger.ai_key', '');
        $baseUrl = rtrim((string) config('messenger.ai_base_url', 'https://openrouter.ai/api/v1'), '/');
        $model = (string) config('messenger.ai_vision_model', 'auto/best-vision');

        if ($key === '') {
            throw new \RuntimeException('AI_API_KEY is not configured.');
        }

        $response = Http::timeout(90)
            ->withHeaders(['Authorization' => 'Bearer '.$key])
            ->post($baseUrl.'/chat/completions', [
                'model' => $model,
                'messages' => $messages,
                'temperature' => $this->visionTemperature(),
                'max_tokens' => $this->visionMaxTokens(),
            ]);

        if ($response->failed()) {
            Log::warning('thunderbot.vision.failed', [
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 500),
            ]);
            throw new \RuntimeException('Vision model error (HTTP '.$response->status().').');
        }

        $usage = $response->json('usage');
        $usage = is_array($usage) ? [
            'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
            'total_tokens' => (int) ($usage['total_tokens'] ?? 0),
        ] : null;

        return [
            'text' => (string) ($response->json('choices.0.message.content') ?? ''),
            'usage' => $usage,
            'model' => (string) ($response->json('model') ?? $model),
        ];
    }

    protected array $lastVisionUsage = [];

    /**
     * Per-workspace vision sampling overrides; defaults keep the
     * previous behavior (0.2 / 400).
     */
    protected function visionTemperature(): float
    {
        $t = (float) ($this->workspace?->setting('vision_temperature', 0.2) ?? 0.2);

        return max(0.0, min(2.0, $t));
    }

    protected function visionMaxTokens(): int
    {
        $n = (int) ($this->workspace?->setting('vision_max_tokens', 400) ?? 400);

        return max(100, min(2000, $n));
    }

    protected function logVisionUsage(ProductImageMatch $match, array $vision): void
    {
        $conversation = $match->conversation;
        $workspaceId = $conversation?->page?->workspace_id ?? $match->workspace_id;
        AiUsageTracker::log(
            $workspaceId,
            $conversation?->id,
            $vision['model'] ?? null,
            $vision['usage'] ?? null,
            'vision'
        );
    }

    protected function extractJson(string $content): array
    {
        $start = strpos($content, '{');
        $end = strrpos($content, '}');
        if ($start === false || $end === false || $end <= $start) {
            return [];
        }
        $decoded = json_decode(substr($content, $start, $end - $start + 1), true);

        return is_array($decoded) ? $decoded : [];
    }
}
