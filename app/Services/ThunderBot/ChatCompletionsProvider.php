<?php

namespace App\Services\ThunderBot;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * OpenAI-compatible chat provider with tool calling.
 *
 * Points at Boss's OmniRoute gateway by default (AI_BASE_URL) and falls back
 * to OpenRouter when AI_BASE_URL is the OpenRouter endpoint. Key and model
 * come from AI_API_KEY / AI_MODEL.
 */
class ChatCompletionsProvider implements AiProvider
{
    public function chat(array $messages, array $tools, array $options = []): AiResult
    {
        $key = (string) config('messenger.ai_key', '');
        $baseUrl = rtrim((string) config('messenger.ai_base_url', 'https://openrouter.ai/api/v1'), '/');

        if ($key === '') {
            throw new \RuntimeException('AI_API_KEY is not configured.');
        }

        $headers = ['Authorization' => 'Bearer '.$key];
        if (str_contains($baseUrl, 'openrouter.ai')) {
            $headers['HTTP-Referer'] = (string) config('app.url');
            $headers['X-Title'] = 'Thunder Bot';
        }

        // Per-workspace overrides (ThunderBotBrain passes the workspace's
        // ai_temperature / ai_max_tokens settings); defaults keep the
        // previous behavior.
        $temperature = (float) ($options['temperature'] ?? 0.4);
        $maxTokens = (int) ($options['max_tokens'] ?? 800);

        $response = Http::timeout(90)
            ->withHeaders($headers)
            ->post($baseUrl.'/chat/completions', [
                'model' => config('messenger.ai_model'),
                'messages' => $messages,
                'tools' => $tools,
                'tool_choice' => 'auto',
                'temperature' => $temperature,
                'max_tokens' => $maxTokens,
            ]);

        if ($response->failed()) {
            Log::error('thunderbot.ai.failed', [
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 2000),
            ]);

            throw new \RuntimeException('AI provider error (HTTP '.$response->status().').');
        }

        $message = $response->json('choices.0.message', []);

        $toolCalls = [];
        foreach ($message['tool_calls'] ?? [] as $tc) {
            $args = $tc['function']['arguments'] ?? '{}';
            $toolCalls[] = [
                'id' => $tc['id'] ?? (string) Str::uuid(),
                'name' => $tc['function']['name'] ?? '',
                'arguments' => is_string($args) ? (json_decode($args, true) ?: []) : (array) $args,
            ];
        }

        $usage = $response->json('usage');
        $usage = is_array($usage) ? [
            'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
            'total_tokens' => (int) ($usage['total_tokens'] ?? 0),
        ] : null;

        return new AiResult(
            content: $message['content'] ?? null,
            toolCalls: $toolCalls,
            usage: $usage,
            model: (string) ($response->json('model') ?? config('messenger.ai_model')),
            rawMessage: [
                'role' => 'assistant',
                'content' => $message['content'] ?? null,
                'tool_calls' => array_map(fn (array $tc) => [
                    'id' => $tc['id'],
                    'type' => 'function',
                    'function' => [
                        'name' => $tc['name'],
                        'arguments' => json_encode($tc['arguments']),
                    ],
                ], $toolCalls),
            ],
        );
    }
}
