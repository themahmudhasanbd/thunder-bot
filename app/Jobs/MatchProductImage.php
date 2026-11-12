<?php

namespace App\Jobs;

use App\Models\Conversation;
use App\Models\ProductImageMatch;
use App\Services\ThunderBot\CartTracker;
use App\Services\ThunderBot\ProductImageMatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Runs vision product matching for a customer-sent photo and replies
 * with the matched product + price (or a graceful fallback).
 * Never throws — every failure path updates the match record and,
 * where safe, tells the customer what happened.
 */
class MatchProductImage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public string $matchId) {}

    public function handle(ProductImageMatcher $matcher): void
    {
        $match = ProductImageMatch::with(['conversation.page', 'workspace'])->find($this->matchId);
        if (! $match || $match->status !== 'pending') {
            return;
        }

        $conversation = $match->conversation;
        if (! $conversation) {
            $match->update(['status' => 'failed', 'error' => 'conversation deleted']);

            return;
        }

        if ($conversation->opted_out || $conversation->status === 'human') {
            $match->update(['status' => 'failed', 'error' => 'suppressed: opted out or human handoff']);

            return;
        }

        $dataUrl = $this->imageDataUrl($match);
        if (! $dataUrl) {
            $match->update(['status' => 'failed', 'error' => 'image file missing or unreadable']);
            $this->reply($conversation, 'দুঃখিত, আপনার পাঠানো ছবিটা খুলতে পারিনি। পণ্যের নাম লিখে পাঠান, আমি খুঁজে দিচ্ছি।');

            return;
        }

        try {
            $matcher->match($match, $dataUrl);
        } catch (\Throwable $e) {
            Log::warning('thunderbot.image.match_failed', [
                'match_id' => $match->id,
                'error' => $e->getMessage(),
            ]);
            $match->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);
            $this->reply($conversation, 'দুঃখিত, ছবিটা দেখতে এখন সমস্যা হচ্ছে। পণ্যের নাম বা বর্ণনা লিখে পাঠান।');

            return;
        }

        $match->refresh();

        if ($match->status === 'matched') {
            $product = $match->matched_product ?? [];
            $name = $product['name'] ?? 'পণ্যটি';
            $price = isset($product['price']) ? '৳'.number_format((float) $product['price']) : null;

            CartTracker::touchProduct($conversation, [
                'id' => $product['id'] ?? '',
                'name' => $name,
                'price' => $product['price'] ?? null,
            ]);

            $text = 'ছবিটা দেখে মনে হচ্ছে এটা আমাদের "'.$name.'"';
            if ($price) {
                $text .= ' — দাম '.$price;
            }
            $text .= "\n\nঅর্ডার করতে চান? নাম, মোবাইল নম্বর আর ঠিকানা পাঠিয়ে দিন।";
            $this->reply($conversation, $text);
        } elseif ($match->status === 'no_match') {
            $this->reply($conversation, 'দুঃখিত, এই ছবির সাথে মিলে এমন পণ্য আমাদের ক্যাটালগে খুঁজে পাইনি। পণ্যের নাম লিখে পাঠান, আমি খুঁজে দিচ্ছি।');
        }
    }

    protected function imageDataUrl(ProductImageMatch $match): ?string
    {
        if (! $match->image_path || ! Storage::disk('public')->exists($match->image_path)) {
            return null;
        }

        $bytes = Storage::disk('public')->get($match->image_path);
        if (! is_string($bytes) || $bytes === '' || strlen($bytes) > 8 * 1024 * 1024) {
            return null;
        }

        $mime = Storage::disk('public')->mimeType($match->image_path) ?: 'image/jpeg';

        return 'data:'.$mime.';base64,'.base64_encode($bytes);
    }

    protected function reply(Conversation $conversation, string $text): void
    {
        try {
            $result = $conversation->page->messengerClient()->setConversation($conversation)->sendText($conversation->psid, $text);
        } catch (\Throwable $e) {
            Log::warning('thunderbot.image.reply_failed', ['error' => $e->getMessage()]);

            return;
        }

        if (isset($result['error']) || ($result['suppressed'] ?? false) === true) {
            Log::warning('thunderbot.image.reply_failed', ['error' => $result['error'] ?? 'suppressed']);

            return;
        }

        $conversation->messages()->create([
            'direction' => 'out',
            'body' => $text,
            'payload' => ['source' => 'image_match'],
        ]);
        $conversation->update(['last_message_at' => now()]);
    }
}
