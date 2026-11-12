<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Models\ProductSource;
use App\Services\ThunderBot\CatalogValidator;
use App\Services\ThunderBot\ProductImportException;
use App\Services\ThunderBot\ProductImportService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use App\Support\CsvSanitizer;

class ProductSourceController extends Controller
{
    private function sourceFor(Request $request): ProductSource
    {
        $source = ProductSource::where('workspace_id', $request->user()->workspace_id)->first();

        if (!$source) {
            abort(404, 'No product source configured for this workspace yet.');
        }

        return $source;
    }

    public function show(Request $request)
    {
        $source = $this->sourceFor($request);

        return response()->json(['product_source' => [
            'id' => $source->id,
            'name' => $source->name,
            'type' => $source->type,
            'config' => $source->config ?? [],
            'bot_persona' => $source->bot_persona,
            'knowledge_base' => $source->knowledge_base ?? [],
            'updated_at' => $source->updated_at,
        ]]);
    }

    public function update(Request $request)
    {
        $source = $this->sourceFor($request);

        $data = $request->validate([
            'bot_persona' => ['sometimes', 'nullable', 'string'],
            'knowledge_base' => ['sometimes', 'nullable', 'array'],
            'config' => ['sometimes', 'nullable', 'array'],
        ]);

        $updates = [];
        if (array_key_exists('bot_persona', $data)) {
            $updates['bot_persona'] = $data['bot_persona'];
        }
        // Normalize to the canonical {question, answer} shape; partial
        // updates never wipe entries that weren't sent.
        if (array_key_exists('knowledge_base', $data) && is_array($data['knowledge_base'])) {
            $updates['knowledge_base'] = CatalogValidator::normalizeKnowledgeBase($data['knowledge_base']);
        }
        // Config is merged over the existing value (never wiped) and any
        // catalog items are validated first.
        if (array_key_exists('config', $data) && is_array($data['config'])) {
            $config = array_merge($source->config ?? [], $data['config']);
            if (array_key_exists('catalog', $config) && is_array($config['catalog'])) {
                $config['catalog'] = CatalogValidator::validateCatalog($config['catalog']);

                // Plan gate: the new catalog replaces the old one, so its
                // item count must fit the plan's product limit.
                $productLimit = app(\App\Services\ThunderBot\PlanLimitService::class)
                    ->effectivePlan($request->user()->workspace)?->limit('max_products');
                if ($productLimit !== null && count($config['catalog']) > $productLimit) {
                    return response()->json([
                        'message' => "Product limit exceeded: your plan allows {$productLimit} products.",
                        'code' => 'plan_limit_exceeded',
                        'metric' => 'max_products',
                    ], 422);
                }
            }
            if (array_key_exists('order_fields', $config) && is_array($config['order_fields'])) {
                $config['order_fields'] = CatalogValidator::validateOrderFields($config['order_fields']);
            }
            $updates['config'] = $config;
        }

        $source->update($updates);

        return response()->json(['product_source' => [
            'id' => $source->id,
            'name' => $source->name,
            'type' => $source->type,
            'config' => $source->fresh()->config ?? [],
            'bot_persona' => $source->fresh()->bot_persona,
            'knowledge_base' => $source->fresh()->knowledge_base ?? [],
            'updated_at' => $source->fresh()->updated_at,
        ]]);
    }

    /** Streamed CSV export of the workspace's product catalog. */
    public function export(Request $request)
    {
        $source = $this->sourceFor($request);
        $catalog = $source->config['catalog'] ?? [];

        $filename = 'products-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($catalog) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['id', 'name', 'price', 'original_price', 'category', 'stock', 'image_url', 'description']);

            foreach ($catalog as $item) {
                fputcsv($out, CsvSanitizer::row([
                    $item['id'] ?? '',
                    $item['name'] ?? '',
                    $item['price'] ?? '',
                    $item['original_price'] ?? '',
                    $item['category'] ?? '',
                    $item['stock'] ?? '',
                    $item['image_url'] ?? '',
                    $item['description'] ?? '',
                ]));
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /**
     * CSV import (multipart `file`). Rows are validated with the same
     * catalog rules as the dashboard editor; existing ids are updated,
     * missing ids are created. Capped at 2000 rows.
     * Returns {created, updated, skipped, errors[]}.
     */
    public function import(Request $request)
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:5120'],
        ]);

        $source = $this->sourceFor($request);

        $handle = fopen($data['file']->getRealPath(), 'r');
        if (!$handle) {
            return response()->json(['message' => 'Could not read the uploaded file.'], 422);
        }

        $header = fgetcsv($handle);
        if (!$header) {
            fclose($handle);

            return response()->json(['message' => 'The CSV file is empty.'], 422);
        }
        $header = array_map(fn ($h) => strtolower(trim((string) $h)), $header);
        $allowed = ['id', 'name', 'price', 'original_price', 'category', 'stock', 'image_url', 'description'];

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $errors = [];
        $incoming = [];
        $rowNumber = 1; // header is row 1

        while (($row = fgetcsv($handle)) !== false) {
            $rowNumber++;
            if ($rowNumber > 2001) {
                $errors[] = ['row' => $rowNumber, 'error' => 'Row cap of 2000 exceeded — remaining rows ignored.'];
                break;
            }
            if (count(array_filter($row, fn ($v) => trim((string) $v) !== '')) === 0) {
                $skipped++;
                continue;
            }

            $item = [];
            foreach ($header as $i => $col) {
                if (in_array($col, $allowed, true)) {
                    $item[$col] = trim((string) ($row[$i] ?? ''));
                }
            }
            // Drop empty-string optionals so validation treats them as absent.
            foreach (['original_price', 'category', 'stock', 'image_url', 'description', 'id'] as $opt) {
                if (($item[$opt] ?? '') === '') {
                    unset($item[$opt]);
                }
            }

            try {
                $validated = CatalogValidator::validateCatalog([$item]);
                $incoming[] = $validated[0];
            } catch (\Illuminate\Validation\ValidationException $e) {
                $skipped++;
                $errors[] = ['row' => $rowNumber, 'error' => implode(' ', array_map(
                    fn ($msgs) => implode(' ', (array) $msgs),
                    $e->errors()
                ))];
            }
        }
        fclose($handle);

        $catalog = $source->config['catalog'] ?? [];
        $byId = [];
        foreach ($catalog as $existing) {
            $byId[(string) ($existing['id'] ?? '')] = $existing;
        }

        foreach ($incoming as $item) {
            $id = (string) ($item['id'] ?? '');
            if ($id !== '' && isset($byId[$id])) {
                $byId[$id] = array_merge($byId[$id], $item);
                $updated++;
            } else {
                if ($id === '') {
                    $item['id'] = 'p_'.Str::random(12);
                }
                $byId[(string) $item['id']] = $item;
                $created++;
            }
        }

        $config = $source->config ?? [];
        $config['catalog'] = array_values($byId);
        $source->update(['config' => $config]);

        return response()->json([
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'errors' => $errors,
        ]);
    }

    /** Delete several catalog products by id. */
    public function bulkDeleteProducts(Request $request)
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'max:2000'],
            'ids.*' => ['string'],
        ]);

        $source = $this->sourceFor($request);

        $ids = array_map('strval', $data['ids']);
        $catalog = $source->config['catalog'] ?? [];
        $before = count($catalog);
        $catalog = array_values(array_filter(
            $catalog,
            fn ($item) => !in_array((string) ($item['id'] ?? ''), $ids, true)
        ));

        $config = $source->config ?? [];
        $config['catalog'] = $catalog;
        $source->update(['config' => $config]);

        return response()->json(['deleted' => $before - count($catalog)]);
    }

    /**
     * Step 1 of AI import — upload a file (CSV/XLSX/XLS/DOCX/DOC/TXT),
     * get back a validated preview. Nothing is created yet.
     */
    public function aiImport(Request $request, ProductImportService $importer)
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'mimetypes:text/csv,text/plain,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'max:10240'],
        ]);

        // Extension allowlist on top of mime sniffing (mimes can lie).
        $ext = strtolower($data['file']->getClientOriginalExtension());
        if (!in_array($ext, ['csv', 'xlsx', 'xls', 'doc', 'docx', 'txt'], true)) {
            return response()->json([
                'message' => 'Unsupported file type. Use CSV, XLSX, XLS, DOCX, DOC or TXT.',
                'code' => 'unsupported_file',
            ], 422);
        }

        $source = $this->sourceFor($request);

        try {
            $preview = $importer->preview($data['file'], $source, $request->user());
        } catch (ProductImportException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->errorCode,
            ], $e->status());
        }

        return response()->json($preview);
    }

    /**
     * Step 2 of AI import — confirm preview rows (by index) and create them.
     * Enforces the workspace max_products plan limit before writing.
     */
    public function aiImportConfirm(Request $request, ProductImportService $importer)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'size:32'],
            'indexes' => ['required', 'array', 'max:2000'],
            'indexes.*' => ['integer', 'min:0'],
        ]);

        try {
            $result = $importer->confirm($data['token'], $data['indexes'], $request->user());
        } catch (ProductImportException $e) {
            $payload = ['message' => $e->getMessage(), 'code' => $e->errorCode];
            if ($e->errorCode === 'plan_limit_exceeded') {
                $payload = array_merge($payload, $e->context);
            }

            return response()->json($payload, $e->status());
        }

        return response()->json($result);
    }

    /** Import history for the workspace's product source. */
    public function importHistory(Request $request, ProductImportService $importer)
    {
        $source = $this->sourceFor($request);

        return response()->json(['imports' => $importer->history($source)]);
    }
}
