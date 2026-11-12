<?php

namespace App\Services\ThunderBot;

use Illuminate\Support\Str;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Validation + normalization for dashboard-managed catalogs and
 * knowledge bases. Never wipes fields that weren't sent.
 */
class CatalogValidator
{
    /**
     * Validate config.catalog items. Auto-generates an id when missing.
     * Extra item keys (description, category, brand, images, url, currency)
     * are preserved untouched.
     *
     * @throws ValidationException
     */
    public static function validateCatalog(array $catalog): array
    {
        $out = [];
        foreach (array_values($catalog) as $i => $item) {
            if (!is_array($item)) {
                throw ValidationException::withMessages([
                    "config.catalog.{$i}" => 'Each catalog item must be an object.',
                ]);
            }

            $validated = Validator::make($item, [
                'id' => ['sometimes', 'nullable', 'string', 'max:100'],
                'name' => ['required', 'string', 'max:255'],
                'price' => ['required', 'numeric', 'min:0'],
                'original_price' => ['nullable', 'numeric', 'min:0'],
                'image_url' => ['nullable', 'url', 'max:2048'],
                'stock' => ['nullable', 'integer', 'min:0'],
            ], [], [
                'name' => "config.catalog.{$i}.name",
                'price' => "config.catalog.{$i}.price",
            ])->validate();

            if (empty($validated['id'])) {
                $validated['id'] = 'p_'.Str::random(12);
            }

            // Preserve unvalidated extra keys, validated keys win.
            $out[] = array_merge($item, $validated);
        }

        return $out;
    }

    /**
     * Normalize knowledge-base entries to the canonical
     * [['question' => ..., 'answer' => ...]] shape. Accepts the legacy
     * {q, a} shape too.
     *
     * @throws ValidationException
     */
    /**
     * Validate the store's order-fields config (name|phone|address => required|optional).
     * Missing keys default to required; at least one field must stay required.
     */
    public static function validateOrderFields(array $fields): array
    {
        $out = [];
        foreach (['name', 'phone', 'address'] as $key) {
            $value = $fields[$key] ?? 'required';
            if (!in_array($value, ['required', 'optional'], true)) {
                throw ValidationException::withMessages([
                    "config.order_fields.{$key}" => 'Must be either required or optional.',
                ]);
            }
            $out[$key] = $value;
        }

        if (!in_array('required', $out, true)) {
            throw ValidationException::withMessages([
                'config.order_fields' => 'At least one order field must be required.',
            ]);
        }

        return $out;
    }

    public static function normalizeKnowledgeBase(array $kb): array
    {
        $out = [];
        foreach (array_values($kb) as $i => $entry) {
            if (!is_array($entry)) {
                throw ValidationException::withMessages([
                    "knowledge_base.{$i}" => 'Each entry must be an object.',
                ]);
            }
            $question = $entry['question'] ?? $entry['q'] ?? null;
            $answer = $entry['answer'] ?? $entry['a'] ?? null;

            $validated = Validator::make(
                ['question' => $question, 'answer' => $answer],
                [
                    'question' => ['required', 'string', 'max:2000'],
                    'answer' => ['required', 'string', 'max:5000'],
                ],
                [],
                ['question' => "knowledge_base.{$i}.question", 'answer' => "knowledge_base.{$i}.answer"]
            )->validate();

            $out[] = $validated;
        }

        return $out;
    }
}
