<?php

namespace App\Services\ThunderBot;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Verifies Google Identity Services ID tokens (RS256) without extra
 * composer packages. Uses Google's published certs, cached for 1 hour.
 */
class GoogleAuthService
{
    private const CERTS_URL = 'https://www.googleapis.com/oauth2/v3/certs';

    /**
     * @return array{claims: array}|array{error: string}
     */
    public function verifyIdToken(string $idToken): array
    {
        $parts = explode('.', $idToken);
        if (count($parts) !== 3) {
            return ['error' => 'Malformed ID token'];
        }
        [$b64Header, $b64Payload, $b64Sig] = $parts;

        $header = json_decode($this->b64urlDecode($b64Header), true);
        $payload = json_decode($this->b64urlDecode($b64Payload), true);
        if (!is_array($header) || !is_array($payload)) {
            return ['error' => 'Malformed ID token'];
        }
        if (($header['alg'] ?? '') !== 'RS256' || empty($header['kid'])) {
            return ['error' => 'Unsupported token algorithm'];
        }

        $certs = $this->getCerts();
        $jwk = null;
        foreach ($certs as $c) {
            if (($c['kid'] ?? '') === $header['kid']) {
                $jwk = $c;
                break;
            }
        }
        if (!$jwk || empty($jwk['n']) || empty($jwk['e'])) {
            return ['error' => 'Unknown signing key'];
        }

        $publicKey = $this->jwkToPem($jwk['n'], $jwk['e']);
        if (!$publicKey) {
            return ['error' => 'Invalid signing key'];
        }

        $sig = $this->b64urlDecode($b64Sig);
        $ok = openssl_verify("$b64Header.$b64Payload", $sig, $publicKey, OPENSSL_ALGO_SHA256);
        if ($ok !== 1) {
            return ['error' => 'Invalid token signature'];
        }

        // Claim checks
        $iss = $payload['iss'] ?? '';
        if ($iss !== 'accounts.google.com' && $iss !== 'https://accounts.google.com') {
            return ['error' => 'Invalid token issuer'];
        }
        $clientId = env('GOOGLE_CLIENT_ID');
        if (empty($clientId)) {
            return ['error' => 'Google login is not configured'];
        }
        $aud = $payload['aud'] ?? '';
        if ($aud !== $clientId) {
            return ['error' => 'Token audience mismatch'];
        }
        if (empty($payload['exp']) || $payload['exp'] < time()) {
            return ['error' => 'Token expired'];
        }
        if (empty($payload['email'])) {
            return ['error' => 'No email in token'];
        }

        return ['claims' => $payload];
    }

    private function getCerts(): array
    {
        return Cache::remember('google_oauth_certs', 3600, function () {
            $res = Http::timeout(10)->get(self::CERTS_URL);
            if (!$res->successful()) {
                return [];
            }
            return $res->json('keys', []);
        });
    }

    private function jwkToPem(string $n, string $e): ?string
    {
        $modulus = $this->b64urlDecode($n);
        $exponent = $this->b64urlDecode($e);

        // ASN.1 DER encode RSAPublicKey -> SubjectPublicKeyInfo
        $modulus = $this->derEncodeInteger($modulus);
        $exponent = $this->derEncodeInteger($exponent);
        $rsaPub = $this->derEncodeSequence($modulus . $exponent);
        // AlgorithmIdentifier bytes below are already a complete DER SEQUENCE — do NOT re-wrap.
        $algId = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
        $spki = $this->derEncodeSequence(
            $algId
            . "\x03" . $this->derEncodeLength(strlen($rsaPub) + 1) . "\x00" . $rsaPub
        );
        $pem = "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($spki), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
        return $pem;
    }

    private function derEncodeLength(int $len): string
    {
        if ($len < 128) {
            return chr($len);
        }
        $bytes = '';
        while ($len > 0) {
            $bytes = chr($len & 0xff) . $bytes;
            $len >>= 8;
        }
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    private function derEncodeInteger(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '') {
            $bytes = "\x00";
        }
        if ((ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00" . $bytes;
        }
        return "\x02" . $this->derEncodeLength(strlen($bytes)) . $bytes;
    }

    private function derEncodeSequence(string $bytes): string
    {
        return "\x30" . $this->derEncodeLength(strlen($bytes)) . $bytes;
    }

    private function b64urlDecode(string $data): string
    {
        $remainder = strlen($data) % 4;
        if ($remainder) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        return base64_decode(strtr($data, '-_', '+/'));
    }
}
