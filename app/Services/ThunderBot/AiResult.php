<?php

namespace App\Services\ThunderBot;

/**
 * Normalized single-turn result from an AI provider.
 */
class AiResult
{
    /**
     * @param string|null $content   Final assistant text (null when only tool calls)
     * @param array       $toolCalls Each: ['id'=>string,'name'=>string,'arguments'=>array]
     * @param array       $rawMessage The raw assistant message array (for multi-turn tool loops)
     * @param array|null  $usage     ['prompt_tokens'=>int,'completion_tokens'=>int,'total_tokens'=>int]
     * @param string|null $model     Model id actually used (from the provider response)
     */
    public function __construct(
        public ?string $content,
        public array $toolCalls = [],
        public array $rawMessage = [],
        public ?array $usage = null,
        public ?string $model = null,
    ) {}
}
