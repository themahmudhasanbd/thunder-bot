<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PlatformSetting;
use App\Services\ThunderBot\TwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Opt-in TOTP two-factor authentication.
 *
 * Flow: setup → (user scans QR / enters secret in authenticator app) →
 * confirm with a code → enabled. While enabled, login returns a 202
 * challenge instead of a token; POST /api/auth/2fa/verify exchanges the
 * challenge + TOTP code (or a single-use backup code) for a normal token.
 */
class TwoFactorController extends Controller
{
    /**
     * Start 2FA enrollment. Stores a fresh secret but does NOT enable 2FA
     * yet — the user must confirm with a valid code first.
     */
    public function setup(Request $request)
    {
        $user = $request->user();

        if ($user->totp_enabled) {
            return response()->json(['message' => 'Two-factor authentication is already enabled.'], 422);
        }

        $secret = TwoFactorService::generateSecret();
        $user->totp_secret = $secret;
        $user->totp_enabled = false;
        $user->save();

        $backupCodes = TwoFactorService::generateBackupCodes();
        TwoFactorService::storeBackupCodes($user->fresh(), $backupCodes);

        $uri = TwoFactorService::otpauthUri($user->email, $secret);

        return response()->json([
            'otpauth_uri' => $uri,
            'qr_svg' => TwoFactorService::qrSvg($uri),
            'backup_codes' => $backupCodes,
        ]);
    }

    /** Verify a code against the pending secret and enable 2FA. */
    public function confirm(Request $request)
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:16']]);

        $user = $request->user()->fresh();

        if ($user->totp_enabled) {
            return response()->json(['message' => 'Two-factor authentication is already enabled.'], 422);
        }

        if (empty($user->totp_secret) || !TwoFactorService::verifyCode($user->totp_secret, $data['code'])) {
            return response()->json(['message' => 'Invalid code.'], 422);
        }

        $user->totp_enabled = true;
        $user->save();

        return response()->json(['ok' => true, 'totp_enabled' => true]);
    }

    /** Disable 2FA (requires a valid code) and clear secret + backup codes. */
    public function disable(Request $request)
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:32']]);

        $user = $request->user()->fresh();

        if (!$user->totp_enabled) {
            return response()->json(['message' => 'Two-factor authentication is not enabled.'], 422);
        }

        $ok = TwoFactorService::verifyCode((string) $user->totp_secret, $data['code'])
            || TwoFactorService::consumeBackupCode($user, $data['code']);

        if (!$ok) {
            return response()->json(['message' => 'Invalid code.'], 422);
        }

        $user->totp_secret = null;
        $user->totp_enabled = false;
        $user->totp_backup_codes = null;
        $user->save();

        return response()->json(['ok' => true, 'totp_enabled' => false]);
    }

    /** Issue a fresh set of backup codes (old ones are voided). */
    public function regenerateBackupCodes(Request $request)
    {
        $user = $request->user()->fresh();

        if (!$user->totp_enabled) {
            return response()->json(['message' => 'Two-factor authentication is not enabled.'], 422);
        }

        $codes = TwoFactorService::generateBackupCodes();
        TwoFactorService::storeBackupCodes($user, $codes);

        return response()->json(['backup_codes' => $codes]);
    }

    /**
     * Public: exchange a login challenge + TOTP code (or backup code) for
     * the normal login response. Throttled.
     */
    public function verify(Request $request)
    {
        $data = $request->validate([
            'challenge' => ['required', 'string'],
            'code' => ['required', 'string', 'max:32'],
        ]);

        try {
            $payload = json_decode(Crypt::decryptString($data['challenge']), true);
        } catch (\Throwable) {
            return response()->json(['message' => 'Invalid or expired challenge.'], 422);
        }

        if (!is_array($payload)
            || empty($payload['uid'])
            || empty($payload['jti'])
            || ($payload['exp'] ?? 0) < now()->timestamp) {
            return response()->json(['message' => 'Invalid or expired challenge.'], 422);
        }

        // Single-use: a challenge that already minted a token is dead,
        // even inside its 5-minute window (replay protection).
        $jtiKey = '2fa_challenge_used:'.$payload['jti'];
        if (Cache::has($jtiKey)) {
            return response()->json(['message' => 'Invalid or expired challenge.'], 422);
        }

        $user = \App\Models\User::find($payload['uid']);
        if (!$user || !$user->is_active || !$user->totp_enabled) {
            return response()->json(['message' => 'Invalid or expired challenge.'], 422);
        }

        $ok = TwoFactorService::verifyCode((string) $user->totp_secret, $data['code'])
            || TwoFactorService::consumeBackupCode($user, $data['code']);

        if (!$ok) {
            Log::warning('thunderbot.auth.2fa_failed', ['user_id' => $user->id]);

            return response()->json(['message' => 'Invalid code.'], 422);
        }

        // Burn the challenge only on success — failed guesses must not
        // lock the legitimate user out of their pending challenge.
        Cache::put($jtiKey, true, now()->addMinutes(10));

        $token = $user->createToken(
            'dashboard',
            ['*'],
            now()->addDays(AuthController::tokenLifetimeDays())
        )->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => $user->toDashboardArray(),
        ]);
    }
}
