<?php

namespace App\Jobs;

use App\Models\CommentDmLog;
use App\Models\Page;
use App\Models\Workspace;
use App\Services\ThunderBot\ProductSourceRegistry;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Comment-to-DM automation: when someone comments on a Page post with a
 * trigger keyword (price, pp, দাম …), send them a private reply in Messenger.
 *
 * Policy guardrails (Meta restricts automated comment outreach):
 *  - OFF by default; the merchant opts in per workspace.
 *  - Only fires on keyword match, never on every comment.
 *  - One DM per commenter per 24h, per workspace.
 *  - Idempotent per comment_id; the Page's own comments are ignored.
 *
 * Post-specific context: when the commented-on post can be fetched, the DM
 * is AI-personalized around the post (and the matched catalog product).
 * Any enrichment failure falls back to the merchant's static template —
 * the DM send itself never breaks because of it.
 */
class ProcessCommentEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 60;

    public function backoff(): array
    {
        return [10, 60, 300];
    }

    public function __construct(public array $payload) {}

    public function handle(): void
    {
        foreach ($this->payload['entry'] ?? [] as $entry) {
            $pageId = (string) ($entry['id'] ?? '');
            if ($pageId === '') {
                continue;
            }

            $page = Page::where('page_id', $pageId)->first();
            if (! $page || ! $page->bot_enabled) {
                continue;
            }

            foreach ($entry['changes'] ?? [] as $change) {
                if (($change['field'] ?? '') !== 'feed') {
                    continue;
                }
                try {
                    $this->handleFeedChange($page, $change['value'] ?? []);
                } catch (\Throwable $e) {
                    Log::error('thunderbot.comment.item_failed', [
                        'page_id' => $pageId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    protected function handleFeedChange(Page $page, array $value): void
    {
        if (($value['item'] ?? '') !== 'comment' || ($value['verb'] ?? '') !== 'add') {
            return;
        }

        $commentId = (string) ($value['comment_id'] ?? '');
        $commenterId = (string) ($value['from']['id'] ?? '');
        $commenterName = (string) ($value['from']['name'] ?? '');
        $text = (string) ($value['message'] ?? '');

        if ($commentId === '' || $commenterId === '' || $commenterId === $page->page_id) {
            return; // not actionable, or the Page's own comment/reply
        }

        $workspace = $page->workspace;
        if (! $workspace) {
            return;
        }

        // Idempotency: never process the same comment twice.
        if (CommentDmLog::where('comment_id', $commentId)->exists()) {
            return;
        }

        if (! (bool) $workspace->setting('comment_dm_enabled', false)) {
            $this->logSkip($workspace->id, $page->id, $commentId, $commenterId, $commenterName, $value, null, 'disabled');

            return;
        }

        $keyword = $this->matchKeyword($text, (string) $workspace->setting('comment_dm_keywords', 'price,pp,দাম'));
        if ($keyword === null) {
            $this->logSkip($workspace->id, $page->id, $commentId, $commenterId, $commenterName, $value, null, 'no_keyword');

            return;
        }

        // Rate limit: one DM per commenter per 24h per workspace.
        $recent = CommentDmLog::where('workspace_id', $workspace->id)
            ->where('commenter_id', $commenterId)
            ->where('message_sent', true)
            ->where('created_at', '>=', now()->subDay())
            ->exists();
        if ($recent) {
            $this->logSkip($workspace->id, $page->id, $commentId, $commenterId, $commenterName, $value, $keyword, 'rate_limited');

            return;
        }

        // Post-specific context: fetch the post the comment was left on so
        // the DM can talk about the actual post/product. On any failure the
        // values stay null and the static template is used.
        $postExcerpt = null;
        $productName = null;
        $productPrice = null;

        $postId = isset($value['post_id']) ? (string) $value['post_id'] : '';
        if ($postId !== '') {
            $post = $this->fetchPost($page, $postId);
            $excerpt = mb_substr(trim((string) ($post['message'] ?? '')), 0, 200);
            if ($excerpt !== '') {
                $postExcerpt = $excerpt;
                $product = $this->matchProduct($workspace, $postExcerpt);
                if ($product !== null) {
                    $name = trim((string) ($product['name'] ?? ''));
                    if ($name !== '') {
                        $productName = $name;
                        $productPrice = $this->formatPrice($product['price'] ?? null);
                    }
                }
            }
        }

        $staticMessage = trim((string) $workspace->setting('comment_dm_message', ''));
        if ($staticMessage === '') {
            $staticMessage = 'Thanks for your interest! I\'ve sent you the details here in Messenger — just reply to this message and I\'ll help you out.';
        }

        // AI-personalized DM when post context is available; static template
        // otherwise. ai_generated is only set when AI text was actually used.
        $message = $staticMessage;
        $aiGenerated = false;
        if ($postExcerpt !== null) {
            $aiMessage = $this->generateDm($text, $keyword, $postExcerpt, $productName, $productPrice);
            if ($aiMessage !== null) {
                $message = $aiMessage;
                $aiGenerated = true;
            }
        }

        $result = $page->messengerClient()->sendPrivateReply($commentId, $message);

        if (isset($result['error'])) {
            $this->logSkip($workspace->id, $page->id, $commentId, $commenterId, $commenterName, $value, $keyword, 'send_failed');
            Log::warning('thunderbot.comment_dm.send_failed', [
                'comment_id' => $commentId,
                'error' => $result['error'],
            ]);

            return;
        }

        CommentDmLog::create([
            'workspace_id' => $workspace->id,
            'page_id' => $page->id,
            'comment_id' => $commentId,
            'commenter_id' => $commenterId,
            'commenter_name' => $commenterName !== '' ? $commenterName : null,
            'post_id' => isset($value['post_id']) ? (string) $value['post_id'] : null,
            'matched_keyword' => $keyword,
            'message_sent' => true,
            'post_excerpt' => $postExcerpt,
            'product_name' => $productName,
            'product_price' => $productPrice,
            'ai_generated' => $aiGenerated,
        ]);

        Log::info('thunderbot.comment_dm.sent', [
            'comment_id' => $commentId,
            'keyword' => $keyword,
            'ai_generated' => $aiGenerated,
        ]);

        // Optional: hide the comment so the price discussion moves to DM.
        if ((bool) $workspace->setting('comment_dm_hide_comment', false)) {
            $page->messengerClient()->setCommentHidden($commentId, true);
        }
    }

    /**
     * Fetch the Facebook post via Graph API. Returns the decoded JSON or
     * null on any failure — never throws, so enrichment can't break the DM.
     */
    protected function fetchPost(Page $page, string $postId): ?array
    {
        $token = $page->decrypted_token;
        if (empty($token)) {
            return null;
        }

        $version = (string) config('messenger.graph_version', 'v25.0');

        try {
            $response = Http::timeout(10)->get(
                "https://graph.facebook.com/{$version}/{$postId}",
                ['fields' => 'message,permalink_url', 'access_token' => $token]
            );

            if ($response->failed()) {
                Log::warning('thunderbot.comment_dm.post_fetch_failed', [
                    'post_id' => $postId,
                    'status' => $response->status(),
                ]);

                return null;
            }

            $data = $response->json();

            return is_array($data) ? $data : null;
        } catch (\Throwable $e) {
            Log::warning('thunderbot.comment_dm.post_fetch_failed', [
                'post_id' => $postId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Match the post text against the workspace catalog by keyword overlap
     * with product names. Returns the best product when it shares >= 2
     * significant words with the post, null otherwise.
     */
    protected function matchProduct(Workspace $workspace, string $postText): ?array
    {
        $words = $this->significantWords($postText);
        if ($words === []) {
            return null;
        }

        $adapter = ProductSourceRegistry::adapterFor($workspace->productSources->first());
        if ($adapter === null) {
            return null;
        }

        $adapter = ProductSourceRegistry::adapterFor($workspace->productSources->first());
        if ($adapter === null) {
            return null;
        }

        try {
            $result = $adapter->searchProducts('', 10);
        } catch (\Throwable $e) {
            Log::warning('thunderbot.comment_dm.catalog_failed', ['error' => $e->getMessage()]);

            return null;
        }

        // searchProducts returns ['query' => …, 'count' => …, 'products' => […]].
        $products = (is_array($result) && isset($result['products']) && is_array($result['products']))
            ? $result['products']
            : [];

        $best = null;
        $bestScore = 0;
        foreach ($products as $product) {
            if (! is_array($product)) {
                continue;
            }
            $shared = count(array_intersect($words, $this->significantWords((string) ($product['name'] ?? ''))));
            if ($shared > $bestScore) {
                $bestScore = $shared;
                $best = $product;
            }
        }

        return ($best !== null && $bestScore >= 2) ? $best : null;
    }

    /**
     * Lowercased unique words of length >= 3 (Unicode-safe).
     */
    protected function significantWords(string $text): array
    {
        $tokens = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = [];
        foreach ($tokens as $token) {
            if (mb_strlen($token) >= 3) {
                $words[] = $token;
            }
        }

        return array_values(array_unique($words));
    }

    /**
     * Format a catalog price with ৳ and western digits, e.g. "৳1499".
     */
    protected function formatPrice(mixed $price): ?string
    {
        if ($price === null || $price === '') {
            return null;
        }
        if (is_numeric($price)) {
            $num = (float) $price;
            $str = (string) (floor($num) == $num ? (int) $num : round($num, 2));
            return '৳'.$str;
        }

        return '৳'.trim((string) $price);
    }

    /**
     * Generate a personalized DM from the post/product context. Returns null
     * on any failure so the caller falls back to the static template.
     */
    protected function generateDm(
        string $commentText,
        string $keyword,
        string $postExcerpt,
        ?string $productName,
        ?string $productPrice
    ): ?string {
        $productLine = '';
        if ($productName !== null && $productName !== '') {
            $productLine = " The post is about: {$productName}";
            $productLine .= $productPrice !== null ? " — {$productPrice}." : '.';
        }

        $system = "You write a short private Messenger DM (max 2 sentences, under 300 chars) from a friendly BD shop. "
            ."Context: customer commented '{$commentText}' (matched keyword: {$keyword}) on the Facebook post: '{$postExcerpt}'."
            .$productLine
            ." Match the comment's language form (Bangla script → Bangla script, Roman Bangla → Roman Bangla, English → English)."
            .' If the comment asks the price and you know it, state it.'
            .' End with a soft nudge to reply here in Messenger. Never invent facts.';

        try {
            $result = app(\App\Services\ThunderBot\AiProvider::class)->chat([
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => "Write the DM reply for this comment: {$commentText}"],
            ], []);

            $text = trim((string) ($result->content ?? ''));

            return $text !== '' ? mb_substr($text, 0, 1000) : null;
        } catch (\Throwable $e) {
            Log::warning('thunderbot.comment_dm.ai_failed', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * First matching keyword (case-insensitive, Unicode-safe), or null.
     */
    protected function matchKeyword(string $text, string $keywordsCsv): ?string
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }

        foreach (explode(',', $keywordsCsv) as $raw) {
            $keyword = trim($raw);
            if ($keyword !== '' && mb_stripos($text, $keyword) !== false) {
                return $keyword;
            }
        }

        return null;
    }

    protected function logSkip(
        string $workspaceId,
        string $pageId,
        string $commentId,
        ?string $commenterId,
        ?string $commenterName,
        array $value,
        ?string $keyword,
        string $reason
    ): void {
        CommentDmLog::create([
            'workspace_id' => $workspaceId,
            'page_id' => $pageId,
            'comment_id' => $commentId,
            'commenter_id' => $commenterId !== '' ? $commenterId : null,
            'commenter_name' => $commenterName !== '' ? $commenterName : null,
            'post_id' => isset($value['post_id']) ? (string) $value['post_id'] : null,
            'matched_keyword' => $keyword,
            'message_sent' => false,
            'skip_reason' => $reason,
        ]);
    }
}
