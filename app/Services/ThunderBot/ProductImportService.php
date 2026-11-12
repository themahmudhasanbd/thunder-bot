<?php

namespace App\Services\ThunderBot;

use App\Models\ProductImport;
use App\Models\ProductSource;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;

class ProductImportService
{
    public const PREVIEW_TTL_MINUTES = 30;
    public const MAX_AI_CHARS = 15000;
    public const MAX_ROWS_DIRECT = 2000;
    public const MAX_ROWS_AI = 500;

    /** Header aliases (normalized) => canonical field. */
    private const HEADER_ALIASES = [
        'name' => 'name', 'title' => 'name', 'product' => 'name',
        'product_name' => 'name', 'item' => 'name', 'item_name' => 'name',
        'price' => 'price', 'dam' => 'price', 'taka' => 'price',
        'amount' => 'price', 'rate' => 'price', 'sell_price' => 'price',
        'original_price' => 'original_price', 'old_price' => 'original_price',
        'regular_price' => 'original_price', 'mrp' => 'original_price',
        'description' => 'description', 'desc' => 'description',
        'details' => 'description', 'detail' => 'description',
        'category' => 'category', 'cat' => 'category', 'type' => 'category',
        'stock' => 'stock', 'qty' => 'stock', 'quantity' => 'stock',
        'inventory' => 'stock',
        'image_url' => 'image_url', 'image' => 'image_url', 'photo' => 'image_url',
        'img' => 'image_url', 'picture' => 'image_url',
        'id' => 'id', 'sku' => 'id', 'code' => 'id',
    ];

    public function __construct(
        protected ChatCompletionsProvider $ai,
        protected PlanLimitService $limits,
    ) {}

    /**
     * Step 1 — parse the file, validate rows, cache a preview.
     *
     * @return array{token, rows, errors, warnings, parse_mode, usage, file_name}
     */
    public function preview(UploadedFile $file, ProductSource $source, User $user): array
    {
        $ext = strtolower($file->getClientOriginalExtension());
        $warnings = [];

        $extracted = $this->extractRows($file, $ext);

        $rows = [];
        $errors = [];
        $parseMode = 'direct';

        if ($extracted['structured'] !== null) {
            [$rows, $errors] = $this->validateRows($extracted['structured'], self::MAX_ROWS_DIRECT);
        } else {
            $parseMode = 'ai';
            $text = mb_substr($extracted['text'], 0, self::MAX_AI_CHARS);
            if (mb_strlen($extracted['text']) > self::MAX_AI_CHARS) {
                $warnings[] = 'Text truncated to '.number_format(self::MAX_AI_CHARS).' characters for AI parsing.';
            }
            $aiRows = $this->parseViaAi($text);
            [$rows, $errors] = $this->validateRows($aiRows, self::MAX_ROWS_AI);
            if (empty($rows) && empty($errors)) {
                $warnings[] = 'The AI could not find any products in this file.';
            }
        }

        $token = Str::random(32);
        Cache::put(
            $this->cacheKey($token),
            [
                'workspace_id' => $source->workspace_id,
                'product_source_id' => $source->id,
                'user_id' => $user->id,
                'rows' => $rows,
                'file_name' => $file->getClientOriginalName(),
                'parse_mode' => $parseMode,
            ],
            now()->addMinutes(self::PREVIEW_TTL_MINUTES)
        );

        $import = ProductImport::create([
            'workspace_id' => $source->workspace_id,
            'product_source_id' => $source->id,
            'user_id' => $user->id,
            'file_name' => $file->getClientOriginalName(),
            'file_size' => $file->getSize() ?? 0,
            'mime' => $file->getClientMimeType(),
            'parse_mode' => $parseMode,
            'rows_parsed' => count($rows) + count($errors),
            'rows_skipped' => count($errors),
            'status' => 'previewed',
        ]);

        return [
            'token' => $token,
            'import_id' => $import->id,
            'rows' => $rows,
            'errors' => $errors,
            'warnings' => $warnings,
            'parse_mode' => $parseMode,
            'usage' => $this->usageFor($source),
            'file_name' => $file->getClientOriginalName(),
        ];
    }

    /**
     * Step 2 — create the accepted rows (by preview index).
     *
     * @return array{created, skipped, usage}
     */
    public function confirm(string $token, array $indexes, User $user): array
    {
        $cached = Cache::get($this->cacheKey($token));
        if (!$cached) {
            throw new ProductImportException('This import preview has expired. Please upload the file again.', 410);
        }
        if ($cached['user_id'] !== $user->id) {
            throw new ProductImportException('This import preview belongs to a different session.', 403);
        }

        $source = ProductSource::where('id', $cached['product_source_id'])
            ->where('workspace_id', $user->workspace_id)
            ->first();
        if (!$source) {
            throw new ProductImportException('Product source not found.', 404);
        }

        $rows = $cached['rows'];
        $accepted = [];
        foreach ($indexes as $i) {
            if (isset($rows[(int) $i])) {
                $accepted[] = $rows[(int) $i];
            }
        }

        $usage = $this->usageFor($source);
        if ($usage['limit'] !== null && $usage['used'] + count($accepted) > $usage['limit']) {
            $fits = max(0, $usage['limit'] - $usage['used']);
            throw new ProductImportException(
                "Plan limit exceeded: only {$fits} more product(s) fit your plan ({$usage['used']} of {$usage['limit']} used).",
                422,
                'plan_limit_exceeded',
                ['fits' => $fits]
            );
        }

        $catalog = $source->config['catalog'] ?? [];
        foreach ($accepted as $item) {
            $catalog[] = $item;
        }
        $config = $source->config ?? [];
        $config['catalog'] = array_values($catalog);
        $source->update(['config' => $config]);

        Cache::forget($this->cacheKey($token));

        ProductImport::where('product_source_id', $source->id)
            ->where('user_id', $user->id)
            ->where('status', 'previewed')
            ->latest()
            ->first()
            ?->update([
                'status' => 'confirmed',
                'rows_created' => count($accepted),
                'note' => $cached['file_name'].' ('.$cached['parse_mode'].')',
            ]);

        return [
            'created' => count($accepted),
            'skipped' => count($rows) - count($accepted),
            // Fresh instance: the limit check above cached the workspace's
            // productSources relation on $source before the update.
            'usage' => $this->usageFor($source->fresh() ?? $source),
        ];
    }

    /** Latest import history for a source. */
    public function history(ProductSource $source, int $limit = 20): array
    {
        return ProductImport::where('product_source_id', $source->id)
            ->latest()
            ->limit($limit)
            ->get()
            ->map(fn ($i) => [
                'id' => $i->id,
                'file_name' => $i->file_name,
                'parse_mode' => $i->parse_mode,
                'rows_parsed' => $i->rows_parsed,
                'rows_created' => $i->rows_created,
                'rows_skipped' => $i->rows_skipped,
                'status' => $i->status,
                'created_at' => $i->created_at?->toISOString(),
            ])
            ->all();
    }

    // ---------------------------------------------------------- internals

    private function cacheKey(string $token): string
    {
        return 'product_import_preview:'.$token;
    }

    private function usageFor(ProductSource $source): array
    {
        $workspace = $source->workspace;
        return $this->limits->usage($workspace, 'max_products');
    }

    /**
     * @return array{structured: array|null, text: string}
     * structured = list of assoc rows when headers were recognized,
     * otherwise null and raw text for the AI path.
     */
    private function extractRows(UploadedFile $file, string $ext): array
    {
        $path = $file->getRealPath();

        switch ($ext) {
            case 'csv':
                $table = $this->readCsv($path);
                break;
            case 'xlsx':
            case 'xls':
                $table = $this->readSpreadsheet($path);
                break;
            case 'docx':
                return ['structured' => null, 'text' => $this->readDocx($path)];
            case 'doc':
                return ['structured' => null, 'text' => $this->readDoc($path, $file->getClientOriginalName())];
            case 'txt':
                $text = (string) file_get_contents($path);
                // A TXT that is really comma/tab-delimited with a header row
                // parses directly; otherwise it goes to the AI.
                $table = $this->sniffDelimited($text);
                if ($table === null) {
                    return ['structured' => null, 'text' => $text];
                }
                break;
            default:
                throw new ProductImportException('Unsupported file type. Use CSV, XLSX, XLS, DOCX, DOC or TXT.', 422);
        }

        $mapped = $this->mapHeaders($table);
        if ($mapped === null) {
            // Messy sheet: flatten to text for the AI.
            $text = implode("\n", array_map(
                fn ($r) => implode(' | ', array_map(fn ($c) => trim((string) $c), $r)),
                array_slice($table, 0, 600)
            ));
            return ['structured' => null, 'text' => $text];
        }

        return ['structured' => $mapped, 'text' => ''];
    }

    private function readCsv(string $path): array
    {
        $handle = fopen($path, 'r');
        if (!$handle) {
            throw new ProductImportException('Could not read the uploaded file.', 422);
        }
        $table = [];
        while (($row = fgetcsv($handle)) !== false) {
            $table[] = $row;
        }
        fclose($handle);
        if (empty($table)) {
            throw new ProductImportException('The file is empty.', 422);
        }

        return $table;
    }

    private function readSpreadsheet(string $path): array
    {
        try {
            $sheet = IOFactory::load($path)->getActiveSheet();
        } catch (\Throwable $e) {
            Log::warning('thunderbot.import.spreadsheet_failed', ['error' => $e->getMessage()]);
            throw new ProductImportException('Could not read the spreadsheet. Make sure it is a valid Excel file.', 422);
        }
        $table = $sheet->toArray();
        if (empty(array_filter($table, fn ($r) => count(array_filter($r, fn ($c) => trim((string) $c) !== ''))))) {
            throw new ProductImportException('The spreadsheet is empty.', 422);
        }

        return array_values($table);
    }

    private function readDocx(string $path): string
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new ProductImportException('Could not read the Word document.', 422);
        }
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        if ($xml === false) {
            throw new ProductImportException('Could not read the Word document.', 422);
        }
        $text = strip_tags(str_replace(['</w:p>', '</w:tr>'], "\n", $xml));
        $text = html_entity_decode($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $text = trim(preg_replace('/[ \t]+/', ' ', $text));
        if (mb_strlen($text) < 10) {
            throw new ProductImportException('No readable text found in the Word document.', 422);
        }

        return $text;
    }

    private function readDoc(string $path, string $originalName): string
    {
        // Legacy binary .doc has no clean PHP reader; best-effort text
        // extraction via `strings`. If that yields nothing useful, ask for .docx.
        $out = [];
        @exec('strings '.escapeshellarg($path).' | head -c 60000', $out);
        $text = trim(implode("\n", $out));
        // Drop obvious binary noise: keep lines with mostly printable text.
        $lines = array_values(array_filter(
            explode("\n", $text),
            fn ($l) => mb_strlen(trim($l)) > 3 && preg_match('/[a-zA-Zঀ-ॿ]{3,}/u', $l)
        ));
        $text = implode("\n", array_slice($lines, 0, 800));
        if (mb_strlen($text) < 20) {
            throw new ProductImportException(
                "Could not extract text from '{$originalName}' (legacy .doc). Please re-save it as .docx and try again.",
                422
            );
        }

        return $text;
    }

    /** Detect a delimited header in plain text; null when not delimited. */
    private function sniffDelimited(string $text): ?array
    {
        $lines = array_values(array_filter(
            array_map('trim', explode("\n", mb_substr($text, 0, 200000))),
            fn ($l) => $l !== ''
        ));
        if (count($lines) < 2) {
            return null;
        }
        $delim = str_contains($lines[0], "\t") ? "\t" : (str_contains($lines[0], ',') ? ',' : null);
        if ($delim === null) {
            return null;
        }
        $table = array_map(fn ($l) => str_getcsv($l, $delim), array_slice($lines, 0, 2001));
        $header = array_map(fn ($h) => $this->normHeader((string) $h), $table[0]);
        if (!in_array('name', $header, true) || !in_array('price', $header, true)) {
            return null;
        }

        return $table;
    }

    /**
     * Map a header row to canonical fields; null when headers are not
     * recognizable (caller falls back to AI parsing).
     */
    private function mapHeaders(array $table): ?array
    {
        if (empty($table)) {
            return null;
        }
        $header = array_map(fn ($h) => $this->normHeader((string) $h), $table[0]);
        if (!in_array('name', $header, true) || !in_array('price', $header, true)) {
            return null;
        }
        $rows = [];
        foreach (array_slice($table, 1) as $row) {
            if (count(array_filter($row, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            $item = [];
            foreach ($header as $i => $col) {
                if (isset(self::HEADER_ALIASES[$col])) {
                    $item[self::HEADER_ALIASES[$col]] = trim((string) ($row[$i] ?? ''));
                }
            }
            foreach (['original_price', 'category', 'stock', 'image_url', 'description', 'id'] as $opt) {
                if (($item[$opt] ?? '') === '') {
                    unset($item[$opt]);
                }
            }
            $rows[] = $item;
        }

        return $rows;
    }

    private function normHeader(string $h): string
    {
        $h = mb_strtolower(trim($h));
        $h = str_replace([' ', '-', '৳', '$'], ['_', '_', '', ''], $h);

        return self::HEADER_ALIASES[$h] ?? $h;
    }

    /**
     * Validate rows with the same catalog rules as the dashboard editor.
     *
     * @return array{0: array, 1: array} [valid rows, per-row errors]
     */
    private function validateRows(array $rows, int $cap): array
    {
        $valid = [];
        $errors = [];
        foreach (array_slice($rows, 0, $cap) as $idx => $row) {
            if (!is_array($row)) {
                $errors[] = ['row' => $idx + 1, 'error' => 'Row is not a valid product entry.'];
                continue;
            }
            if (isset($row['price'])) {
                $row['price'] = $this->normalizePrice($row['price']);
            }
            if (isset($row['original_price'])) {
                $row['original_price'] = $this->normalizePrice($row['original_price']);
            }
            try {
                $validated = CatalogValidator::validateCatalog([$row]);
                $valid[] = $validated[0];
            } catch (\Illuminate\Validation\ValidationException $e) {
                $errors[] = [
                    'row' => $idx + 1,
                    'error' => implode(' ', array_map(
                        fn ($msgs) => implode(' ', (array) $msgs),
                        $e->errors()
                    )),
                ];
            }
        }
        if (count($rows) > $cap) {
            $errors[] = ['row' => null, 'error' => "Row cap of {$cap} exceeded — remaining rows ignored."];
        }

        return [$valid, $errors];
    }

    private function normalizePrice(mixed $price): mixed
    {
        if (is_numeric($price)) {
            return $price;
        }
        // "৳1,499" / "1,499.00 BDT" → 1499(.00)
        $clean = preg_replace('/[^\d.]/', '', (string) $price);
        if ($clean === '' || $clean === null) {
            return $price; // let validation report it
        }
        // Guard against "1.499.00" style garbage.
        if (substr_count($clean, '.') > 1) {
            $parts = explode('.', $clean);
            $dec = array_pop($parts);
            $clean = implode('', $parts).'.'.$dec;
        }

        return $clean;
    }

    /** Ask the AI to extract products from free-form text as strict JSON. */
    private function parseViaAi(string $text): array
    {
        $prompt = <<<'PROMPT'
Extract every product listed in the text below. Respond with ONLY a JSON array — no markdown, no commentary.
Each item: {"name": string (required), "price": number (required, current selling price in BDT, digits only), "original_price": number (optional, crossed-out price if mentioned), "description": string (optional, one line), "category": string (optional), "stock": integer (optional)}.
If a price is missing or unclear for an item, skip that item. Keep descriptions short.
PROMPT;

        try {
            $result = $this->ai->chat(
                [
                    ['role' => 'system', 'content' => $prompt],
                    ['role' => 'user', 'content' => $text],
                ],
                [],
                ['temperature' => 0.1, 'max_tokens' => 2000]
            );
        } catch (\Throwable $e) {
            Log::warning('thunderbot.import.ai_failed', ['error' => $e->getMessage()]);
            throw new ProductImportException('AI parsing failed. Please check the file or try a CSV with name/price columns.', 422);
        }

        $content = trim((string) ($result->content ?? ''));
        // Strip code fences if the model wrapped the JSON.
        $content = preg_replace('/^```(?:json)?\s*/', '', $content);
        $content = preg_replace('/\s*```$/', '', $content);

        $decoded = json_decode($content, true);
        if (!is_array($decoded)) {
            // Try to salvage the first JSON array in the response.
            if (preg_match('/\[.*\]/s', $content, $m)) {
                $decoded = json_decode($m[0], true);
            }
        }
        if (!is_array($decoded)) {
            Log::warning('thunderbot.import.ai_bad_json', ['content' => mb_substr($content, 0, 500)]);
            throw new ProductImportException('AI parsing returned an unreadable result. Please try a CSV with name/price columns.', 422);
        }
        // Normalize: tolerate a single object instead of an array.
        if (isset($decoded['name'])) {
            $decoded = [$decoded];
        }

        return array_values(array_filter($decoded, 'is_array'));
    }
}
