<?php

namespace App\Services\ThunderBot;

/**
 * Provider abstraction for the chat brain. Implementations translate
 * OpenAI-style messages/tools to their upstream API.
 */
interface AiProvider
{
    /**
     * @param array $messages OpenAI-format messages
     * @param array $tools    OpenAI-format tool definitions
     * @param array $options  Optional overrides: ['temperature' => float, 'max_tokens' => int]
     */
    public function chat(array $messages, array $tools, array $options = []): AiResult;
}
