<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\CustomerMemory;
use App\Models\Page;
use App\Models\Workspace;
use App\Services\ThunderBot\MemoryExtractor;
use App\Services\ThunderBot\ChatCompletionsProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MemoryExtractorTest extends TestCase
{
    use RefreshDatabase;

    protected Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('messenger.ai_key', 'test-key');
        Config::set('messenger.ai_base_url', 'https://openrouter.ai/api/v1');

        $workspace = Workspace::create(['name' => 'Test Workspace', 'slug' => 'test-ws']);
        $page = Page::create([
            'workspace_id' => $workspace->id,
            'page_id' => '1116210354903332',
            'name' => 'Test Page',
            'encrypted_token' => Crypt::encryptString('fake-page-token'),
            'bot_enabled' => true,
        ]);
        $this->conversation = Conversation::create([
            'page_id' => $page->id,
            'psid' => '999',
            'status' => 'bot',
        ]);
    }

    protected function extractor(): MemoryExtractor
    {
        return new MemoryExtractor(new ChatCompletionsProvider);
    }

    protected function fakeExtraction(array $facts): void
    {
        Http::fake([
            'openrouter.ai*' => Http::response(['choices' => [['message' => [
                'role' => 'assistant',
                'content' => json_encode($facts),
            ]]]], 200),
        ]);
    }

    public function test_extracts_and_stores_facts(): void
    {
        $this->fakeExtraction([
            ['category' => 'preference', 'content' => 'prefers automatic watches'],
            ['category' => 'order_info', 'content' => 'lives in Dhaka'],
        ]);

        $this->extractor()->extractAndStore(
            $this->conversation,
            'I like automatic watches, I live in Dhaka',
            'Great! Any budget in mind?'
        );

        $memories = CustomerMemory::where('conversation_id', $this->conversation->id)->get();
        $this->assertCount(2, $memories);
        $this->assertEquals('preference', $memories[0]->category);
        $this->assertEquals('prefers automatic watches', $memories[0]->content);
    }

    public function test_empty_extraction_stores_nothing(): void
    {
        $this->fakeExtraction([]);

        $this->extractor()->extractAndStore($this->conversation, 'ok thanks', 'You are welcome!');

        $this->assertEquals(0, CustomerMemory::count());
    }

    public function test_sensitive_facts_are_never_stored(): void
    {
        $this->fakeExtraction([
            ['category' => 'other', 'content' => 'card number 4111 1111 1111 1111'],
            ['category' => 'preference', 'content' => 'likes black dials'],
        ]);

        $this->extractor()->extractAndStore(
            $this->conversation,
            'my card is 4111 1111 1111 1111 and I like black dials',
            'Noted.'
        );

        $memories = CustomerMemory::where('conversation_id', $this->conversation->id)->get();
        $this->assertCount(1, $memories);
        $this->assertEquals('likes black dials', $memories[0]->content);
    }

    public function test_duplicate_facts_are_not_stored_twice(): void
    {
        $this->fakeExtraction([
            ['category' => 'preference', 'content' => 'prefers automatic watches'],
        ]);

        $this->extractor()->extractAndStore($this->conversation, 'I like automatic', 'ok');
        $this->extractor()->extractAndStore($this->conversation, 'I like automatic', 'ok');

        $this->assertEquals(1, CustomerMemory::count());
    }

    public function test_short_messages_are_skipped_without_ai_call(): void
    {
        Http::preventStrayRequests();

        $this->extractor()->extractAndStore($this->conversation, 'ok', 'Sure!');

        $this->assertEquals(0, CustomerMemory::count());
    }
}
