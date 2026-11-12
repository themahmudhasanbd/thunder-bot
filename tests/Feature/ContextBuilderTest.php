<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\CustomerMemory;
use App\Models\Page;
use App\Models\ProductSource;
use App\Models\Workspace;
use App\Services\ThunderBot\ContextBuilder;
use App\Services\ThunderBot\ChatCompletionsProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ContextBuilderTest extends TestCase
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
        ProductSource::create([
            'workspace_id' => $workspace->id,
            'type' => 'manual',
            'name' => 'Test Store',
            'config' => ['api_base' => 'http://127.0.0.1:8000/api/v1'],
            'bot_persona' => 'Test persona: warm boutique assistant.',
            'knowledge_base' => [
                ['q' => 'Do you offer COD?', 'a' => 'Yes, COD across Bangladesh.'],
            ],
        ]);

        $this->conversation = Conversation::create([
            'page_id' => $page->id,
            'psid' => '999',
            'status' => 'bot',
        ]);
    }

    protected function builder(): ContextBuilder
    {
        return new ContextBuilder($this->conversation->fresh(), new ChatCompletionsProvider);
    }

    public function test_layers_are_present_in_fixed_order(): void
    {
        $this->conversation->customerMemories()->create([
            'category' => 'preference',
            'content' => 'prefers automatic watches',
        ]);
        $this->conversation->messages()->create(['direction' => 'in', 'body' => 'hi']);
        $this->conversation->messages()->create(['direction' => 'out', 'body' => 'Hello!']);

        $messages = $this->builder()->build('show me watches');

        $system = $messages[0]['content'];
        $this->assertEquals('system', $messages[0]['role']);

        $posRules = strpos($system, '=== STORE RULES & BOT PERSONA ===');
        $posKb = strpos($system, '=== STORE KNOWLEDGE BASE');
        $posMemory = strpos($system, '=== CUSTOMER MEMORY');
        $posSummary = strpos($system, '=== OLDER CONVERSATION SUMMARY ===');

        $this->assertNotFalse($posRules);
        $this->assertNotFalse($posKb);
        $this->assertNotFalse($posMemory);
        $this->assertNotFalse($posSummary);
        $this->assertTrue($posRules < $posKb && $posKb < $posMemory && $posMemory < $posSummary);

        // Layer contents.
        $this->assertStringContainsString('Test persona: warm boutique assistant.', $system);
        $this->assertStringContainsString('Do you offer COD?', $system);
        $this->assertStringContainsString('prefers automatic watches', $system);

        // Verbatim history then current message.
        $last = end($messages);
        $this->assertEquals('user', $last['role']);
        $this->assertStringContainsString('=== CURRENT CUSTOMER MESSAGE', $last['content']);
        $this->assertStringContainsString('show me watches', $last['content']);
    }

    public function test_inbound_message_is_not_duplicated(): void
    {
        // Simulates the job having persisted the inbound message already.
        $this->conversation->messages()->create(['direction' => 'in', 'body' => 'do you have black watches']);

        $messages = $this->builder()->build('do you have black watches');

        $userTurns = array_filter($messages, fn ($m) => $m['role'] === 'user');
        $bodies = array_map(fn ($m) => $m['content'], array_values($userTurns));

        $this->assertCount(1, $bodies);
        $this->assertStringContainsString('do you have black watches', $bodies[0]);
    }

    public function test_memory_recall_injects_facts(): void
    {
        CustomerMemory::create([
            'conversation_id' => $this->conversation->id,
            'category' => 'language',
            'content' => 'customer speaks Bengali',
        ]);

        $messages = $this->builder()->build('hello');

        $this->assertStringContainsString('[language] customer speaks Bengali', $messages[0]['content']);
    }

    public function test_long_conversation_gets_summarized(): void
    {
        Http::fake([
            'openrouter.ai*' => Http::response(['choices' => [['message' => [
                'role' => 'assistant',
                'content' => '- Customer asked about automatic watches. - Budget around ৳2000.',
            ]]]], 200),
        ]);

        for ($i = 0; $i < 15; $i++) {
            $this->conversation->messages()->create([
                'direction' => $i % 2 === 0 ? 'in' : 'out',
                'body' => "message {$i}",
            ]);
        }

        $messages = $this->builder()->build('any update?');

        $this->conversation->refresh();
        $this->assertNotNull($this->conversation->context_summary);
        $this->assertStringContainsString('automatic watches', $messages[0]['content']);

        // Verbatim window keeps only the last 8.
        $verbatimCount = count(array_filter(
            array_slice($messages, 1, -1),
            fn ($m) => in_array($m['role'], ['user', 'assistant'], true)
        ));
        $this->assertLessThanOrEqual(8, $verbatimCount);
    }

    public function test_bangla_skill_and_short_word_lexicon_are_in_system_prompt(): void
    {
        $messages = $this->builder()->build('pp');

        $system = $messages[0]['content'];

        $posRules = strpos($system, '=== STORE RULES & BOT PERSONA ===');
        $posSkill = strpos($system, '=== BANGLA COMMUNICATION SKILL ===');
        $posLexicon = strpos($system, '=== BD SHOPPER SHORT-WORD LEXICON ===');
        $posKb = strpos($system, '=== STORE KNOWLEDGE BASE');

        $this->assertNotFalse($posSkill);
        $this->assertNotFalse($posLexicon);
        $this->assertTrue($posRules < $posSkill && $posSkill < $posLexicon && $posLexicon < $posKb);

        // Skill specifics: script mirroring, আপনি form, western digits, taka sign.
        $this->assertStringContainsString('Roman Bangla', $system);
        $this->assertStringContainsString('Bangla script', $system);
        $this->assertStringContainsString('আপনি', $system);
        $this->assertStringContainsString('WESTERN digits', $system);
        $this->assertStringContainsString('৳', $system);

        // Lexicon entries: the short forms Boss asked for.
        $this->assertStringContainsString('- pp ', $system);
        $this->assertStringContainsString('price please', $system);
        $this->assertStringContainsString('nite chai', $system);
        $this->assertStringContainsString('cash on delivery', $system);
        $this->assertStringContainsString('delivery charge', $system);
        $this->assertStringContainsString('নিতে চাই', $system);

        // Bare short words must be resolved from context, never questioned.
        $this->assertStringContainsString('NEVER ask "what do you mean?"', $system);
    }

    public function test_skill_blocks_are_present_without_db_persona(): void
    {
        // Code-level default: applies even when the store has no custom persona.
        $source = \App\Models\ProductSource::first();
        $source->update(['bot_persona' => null]);

        $messages = $this->builder()->build('dam koto');

        $system = $messages[0]['content'];
        $this->assertStringContainsString('=== BANGLA COMMUNICATION SKILL ===', $system);
        $this->assertStringContainsString('=== BD SHOPPER SHORT-WORD LEXICON ===', $system);
        $this->assertStringContainsString('Thunder Bot, the friendly shopping assistant', $system);
    }

    public function test_short_conversation_skips_summary_call(): void
    {
        Http::preventStrayRequests();

        $this->conversation->messages()->create(['direction' => 'in', 'body' => 'hi']);

        $messages = $this->builder()->build('hello');

        $this->assertStringContainsString('(none — conversation is short)', $messages[0]['content']);
    }
}
