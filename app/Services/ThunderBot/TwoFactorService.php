<?php

namespace App\Services\ThunderBot;

use App\Models\PlatformSetting;
use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;

/**
 * TOTP two-factor authentication (opt-in per user) plus single-use
 * backup codes.
 *
 * Built on pragmarx/google2fa (RFC 6238 verification, secret generation,
 * otpauth:// provisioning URI) and bacon/bacon-qr-code (SVG QR for the
 * dashboard setup screen). Works fully offline — no network calls.
 */
class TwoFactorService
{
    protected static function google2fa(): Google2FA
    {
        return new Google2FA();
    }

    /** Brand/issuer shown in the authenticator app. */
    public static function brand(): string
    {
        $brand = (string) PlatformSetting::get('platform_brand_name', 'Thunder Bot');

        return trim($brand) !== '' ? trim($brand) : 'Thunder Bot';
    }

    public static function generateSecret(): string
    {
        return static::google2fa()->generateSecretKey();
    }

    public static function otpauthUri(string $email, string $secret): string
    {
        return static::google2fa()->getQRCodeUrl(static::brand(), $email, $secret);
    }

    /** SVG QR code of the provisioning URI (embeddable in the dashboard). */
    public static function qrSvg(string $otpauthUri): string
    {
        $renderer = new ImageRenderer(new RendererStyle(220), new SvgImageBackEnd());

        return (new Writer($renderer))->writeString($otpauthUri);
    }

    /** Verify a 6-digit TOTP code against the secret (±1 step window). */
    public static function verifyCode(string $secret, string $code): bool
    {
        $code = trim($code);
        if (!preg_match('/^\d{6,8}$/', $code)) {
            return false;
        }

        try {
            return static::google2fa()->verifyKey($secret, $code, 1);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Generate $count human-friendly backup codes (plaintext — shown once).
     * Stored form is a bcrypt-hashed JSON array on the user.
     */
    public static function generateBackupCodes(int $count = 8): array
    {
        $codes = [];
        for ($i = 0; $i < $count; $i++) {
            $codes[] = strtoupper(substr(bin2hex(random_bytes(5)), 0, 8));
        }

        return $codes;
    }

    /** Store plaintext codes as a hashed JSON array on the user. */
    public static function storeBackupCodes(User $user, array $codes): void
    {
        $user->totp_backup_codes = array_values(array_map(
            fn (string $c) => Hash::make($c),
            $codes
        ));
        $user->save();
    }

    /**
     * Try a plaintext backup code: single-use — removed from the stored
     * set on success.
     */
    public static function consumeBackupCode(User $user, string $code): bool
    {
        $code = strtoupper(trim($code));
        $hashes = $user->totp_backup_codes ?? [];
        if (!is_array($hashes) || $hashes === []) {
            return false;
        }

        foreach ($hashes as $i => $hash) {
            if (Hash::check($code, (string) $hash)) {
                unset($hashes[$i]);
                $user->totp_backup_codes = array_values($hashes);
                $user->save();

                return true;
            }
        }

        return false;
    }

    public static function remainingBackupCodes(User $user): int
    {
        $hashes = $user->totp_backup_codes ?? [];

        return is_array($hashes) ? count($hashes) : 0;
    }
}
