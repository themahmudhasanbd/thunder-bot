<?php

namespace App\Services\ThunderBot;

use App\Models\Conversation;
use Illuminate\Support\Facades\Log;

/**
 * Proactive customer memory (AvA memory_instructions-inspired).
 *
 * After the assistant replies, a cheap extraction pass pulls durable
 * customer facts (preferences, language, order info, contact details)
 * into `customer_memories`. Recalled as context layer (b) on every reply.
 *
 * Secrets are never stored: card numbers, OTPs, passwords and similar
 * patterns are filtered out before persisting.
 */
class MemoryExtractor
{
    /** Patterns that must never be persisted. */
    protected const SENSITIVE_PATTERNS = [
        '/\b(?:\d[ -]?){13,19}\b/',          // card-like digit runs
        '/\bcvv\b/i',
        '/\bpassword\b/i',
        '/\botp\b.{0,12}\d{4,8}/i',          // "otp 123456" style codes
        '/\bpin\b.{0,12}\d{4,8}/i',
    ];

    protected const VALID_CATEGORIES = ['preference', 'order_info', 'language', 'contact', 'other'];

    public function __construct(protected AiProvider $provider) {}

    public function extractAndStore(Conversation $conversation, string $userText, string $assistantText): void
    {
        $userText = trim($userText);
        if ($userText === '' || mb_strlen($userText) < 4) {
            return;
        }

        try {
            $result = $this->provider->chat([
                ['role' => 'system', 'content' => $this->extractionPrompt()],
                ['role' => 'user', 'content' => "Customer: {$userText}\nAssistant: ".mb_substr($assistantText, 0, 600)],
            ], []);
            AiUsageTracker::logResult($conversation, $result, 'memory');
        } catch (\Throwable $e) {
            Log::warning('thunderbot.memory.extract_failed', ['error' => $e->getMessage()]);

            return;
        }

        $facts = $this->parseFacts((string) ($result->content ?? ''));

        foreach ($facts as $fact) {
            $content = trim((string) ($fact['content'] ?? ''));
            $category = (string) ($fact['category'] ?? 'other');

            if ($content === '' || mb_strlen($content) > 500) {
                continue;
            }
            if (!in_array($category, self::VALID_CATEGORIES, true)) {
                $category = 'other';
            }
            if ($this->isSensitive($content)) {
                Log::info('thunderbot.memory.sensitive_skipped', ['category' => $category]);
                continue;
            }
            if ($conversation->customerMemories()->where('content', $content)->exists()) {
                continue; // dedupe
            }

            $conversation->customerMemories()->create([
                'category' => $category,
                'content' => $content,
            ]);
        }
    }

    protected function extractionPrompt(): string
    {
        return <<<'PROMPT'
        Extract durable customer facts from this chat turn as a JSON list. Each item: {"category": "...", "content": "..."}.
        Categories: preference (tastes, sizes, budget, style), order_info (name, address, city — things useful for future orders), language (preferred language), contact (phone), other.
        Only extract facts that stay true beyond this chat (e.g. "prefers automatic watches", "lives in Dhaka", "speaks Bengali", "phone 01XXXXXXXXX").
        Return [] if there is nothing durable. Return ONLY the JSON list, no other text.
        NEVER include passwords, OTPs, PINs, card numbers or CVV — skip those facts entirely.
        PROMPT;
    }

    protected function parseFacts(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '' || $raw === '[]') {
            return [];
        }

        // Tolerate code fences.
        $raw = preg_replace('/^```(?:json)?|```$/m', '', $raw);
        $raw = trim($raw);

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            // Last resort: try to find a JSON array inside the text.
            if (preg_match('/\[.*\]/s', $raw, $m)) {
                $decoded = json_decode($m[0], true);
            }
        }

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_array')) : [];
    }

    protected function isSensitive(string $content): bool
    {
        foreach (self::SENSITIVE_PATTERNS as $pattern) {
            if (preg_match($pattern, $content)) {
                return true;
            }
        }

        return false;
    }
}
