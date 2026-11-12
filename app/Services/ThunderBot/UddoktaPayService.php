<?php

namespace App\Services\ThunderBot;

use App\Exceptions\ThunderBot\UddoktaPayException;
use App\Models\Invoice;
use App\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * UddoktaPay (Bangladeshi payment gateway) integration — checkout-v2 API.
 *
 * Credential resolution order:
 *   1. platform_settings (managed from the admin dashboard)
 *   2. .env (UDDOKTAPAY_ENABLED / UDDOKTAPAY_SANDBOX / UDDOKTAPAY_BASE_URL / UDDOKTAPAY_API_KEY)
 *   3. hardcoded sandbox defaults (base URL only — the API key must be
 *      configured explicitly so "not configured" stays detectable)
 *
 * IMPORTANT: the success redirect is NOT proof of payment — the webhook
 * always re-verifies server-side via verify-payment before fulfilling.
 *
 * The raw API key is never logged and never returned by any API response;
 * use maskedApiKey() wherever a human needs to see it.
 */
class UddoktaPayService
{
    public const SANDBOX_BASE_URL = 'https://sandbox.uddoktapay.com';

    /** Public sandbox test key from the official UddoktaPay docs. */
    public const SANDBOX_TEST_KEY = '982d381360a69d419689740d9f2e26ce36fb7a50';

    // ------------------------------------------------------------------
    // Configuration
    // ------------------------------------------------------------------

    public function isEnabled(): bool
    {
        return $this->toBool($this->resolve('enabled', 'enabled', true));
    }

    public function isSandbox(): bool
    {
        return $this->toBool($this->resolve('sandbox', 'sandbox', true));
    }

    public function baseUrl(): string
    {
        return rtrim((string) $this->resolve('base_url', 'base_url', self::SANDBOX_BASE_URL), '/');
    }

    public function apiKey(): string
    {
        return trim((string) $this->resolve('api_key', 'api_key', ''));
    }

    /**
     * Online payment is usable only when the feature is enabled AND
     * both credentials resolve to non-empty values.
     */
    public function isConfigured(): bool
    {
        return $this->isEnabled() && $this->baseUrl() !== '' && $this->apiKey() !== '';
    }

    /** Masked key for dashboards and logs — never expose the raw key. */
    public function maskedApiKey(): string
    {
        $key = $this->apiKey();

        return $key === '' ? '' : '****'.substr($key, -4);
    }

    public function webhookUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/webhooks/uddoktapay';
    }

    protected function resolve(string $name, string $configKey, mixed $default): mixed
    {
        $stored = PlatformSetting::get('uddoktapay_'.$name);
        if ($stored !== null && $stored !== '') {
            return $stored;
        }

        $envMapped = config('payments.uddoktapay.'.$configKey);
        if ($envMapped !== null && $envMapped !== '') {
            return $envMapped;
        }

        return $default;
    }

    protected function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $parsed ?? (bool) $value;
    }

    // ------------------------------------------------------------------
    // API calls
    // ------------------------------------------------------------------

    protected function client(): PendingRequest
    {
        return Http::withHeaders([
            'RT-UDDOKTAPAY-API-KEY' => $this->apiKey(),
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ])->timeout(20);
    }

    /**
     * Create a checkout charge for an invoice.
     *
     * @return array{payment_url: string, raw: array}
     *
     * @throws UddoktaPayException
     */
    public function createCharge(Invoice $invoice, User $user): array
    {
        $payload = [
            'full_name' => $user->name ?: 'Thunder Bot client',
            'email' => $user->email ?: 'client@example.com',
            'amount' => number_format((float) $invoice->amount, 2, '.', ''),
            'metadata' => [
                'invoice_id' => $invoice->id,
                'workspace_id' => $invoice->workspace_id,
                'invoice_number' => $invoice->number,
            ],
            'redirect_url' => (string) config('payments.uddoktapay.redirect_url'),
            'return_type' => 'GET',
            'cancel_url' => (string) config('payments.uddoktapay.cancel_url'),
            'webhook_url' => $this->webhookUrl(),
        ];

        try {
            $response = $this->client()->post($this->baseUrl().'/api/checkout-v2', $payload);
        } catch (\Throwable $e) {
            Log::warning('thunderbot.uddoktapay.charge_transport_failed', [
                'invoice_id' => $invoice->id,
                'error' => $e->getMessage(),
            ]);

            throw new UddoktaPayException('Could not reach UddoktaPay. Please try again in a moment.');
        }

        $json = $response->json();

        if (! $response->successful() || ! is_array($json) || ($json['status'] ?? false) !== true || empty($json['payment_url'])) {
            $message = is_array($json) && isset($json['message'])
                ? (string) $json['message']
                : 'UddoktaPay rejected the charge request.';
            Log::warning('thunderbot.uddoktapay.charge_rejected', [
                'invoice_id' => $invoice->id,
                'http' => $response->status(),
                'message' => $message,
            ]);

            throw new UddoktaPayException($message);
        }

        // Persist the gateway invoice id when the API echoes one.
        $gatewayInvoiceId = $json['invoice_id'] ?? null;
        if (is_string($gatewayInvoiceId) && $gatewayInvoiceId !== '' && ! $invoice->uddoktapay_invoice_id) {
            $invoice->update(['uddoktapay_invoice_id' => $gatewayInvoiceId]);
        }

        return ['payment_url' => (string) $json['payment_url'], 'raw' => $json];
    }

    /**
     * Server-side verification of a UddoktaPay invoice id.
     *
     * @return array{status: 'completed'|'pending'|'error', amount: mixed, payment_method: ?string, transaction_id: ?string, sender_number: ?string, metadata: array, raw: array}
     *
     * @throws UddoktaPayException on transport failure
     */
    public function verifyPayment(string $uddoktapayInvoiceId): array
    {
        try {
            $response = $this->client()->post($this->baseUrl().'/api/verify-payment', [
                'invoice_id' => $uddoktapayInvoiceId,
            ]);
        } catch (\Throwable $e) {
            Log::warning('thunderbot.uddoktapay.verify_transport_failed', [
                'uddoktapay_invoice_id' => $uddoktapayInvoiceId,
                'error' => $e->getMessage(),
            ]);

            throw new UddoktaPayException('Could not reach UddoktaPay for verification.');
        }

        $json = $response->json();

        if (! $response->successful() || ! is_array($json)) {
            Log::warning('thunderbot.uddoktapay.verify_bad_response', [
                'uddoktapay_invoice_id' => $uddoktapayInvoiceId,
                'http' => $response->status(),
            ]);

            return $this->normalized('error', [], []);
        }

        $status = strtoupper((string) ($json['status'] ?? 'ERROR'));
        $normalized = match ($status) {
            'COMPLETED' => 'completed',
            'PENDING' => 'pending',
            default => 'error',
        };

        return $this->normalized(
            $normalized,
            $json,
            is_array($json['metadata'] ?? null) ? $json['metadata'] : []
        );
    }

    protected function normalized(string $status, array $json, array $metadata): array
    {
        return [
            'status' => $status,
            'amount' => $json['amount'] ?? null,
            'payment_method' => isset($json['payment_method']) ? (string) $json['payment_method'] : null,
            'transaction_id' => isset($json['transaction_id']) ? (string) $json['transaction_id'] : null,
            'sender_number' => isset($json['sender_number']) ? (string) $json['sender_number'] : null,
            'metadata' => $metadata,
            'raw' => $json,
        ];
    }

    /**
     * Connectivity probe for the admin dashboard: calls verify-payment
     * with a dummy invoice id. Reachable = HTTP 200 with a JSON body
     * containing a `status` field (even ERROR = reachable).
     *
     * The API key is never included in the result.
     */
    public function testConnection(): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'message' => 'UddoktaPay is not configured. Set the API key first.'];
        }

        try {
            $response = $this->client()->post($this->baseUrl().'/api/verify-payment', [
                'invoice_id' => 'test-connection-probe',
            ]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => 'Could not reach '.$this->baseUrl().': '.$e->getMessage()];
        }

        if ($response->status() === 401) {
            return ['ok' => false, 'message' => 'Authentication failed (HTTP 401) — the API key was rejected.'];
        }

        if (! $response->successful()) {
            return ['ok' => false, 'message' => 'UddoktaPay returned HTTP '.$response->status().'.'];
        }

        $json = $response->json();
        if (is_array($json) && array_key_exists('status', $json)) {
            return ['ok' => true, 'detail' => 'Connected to '.$this->baseUrl().'. Probe invoice status: '.$json['status'].'.'];
        }

        return ['ok' => false, 'message' => 'Unexpected response shape from UddoktaPay.'];
    }
}
