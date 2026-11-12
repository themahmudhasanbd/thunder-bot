<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\PasswordResetMail;
use App\Models\PlatformSetting;
use App\Models\ProductSource;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ThunderBot\GoogleAuthService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AuthController extends Controller
{
    /**
     * Pre-computed bcrypt hash of a random string. Used for the dummy
     * password check on unknown emails (see login()).
     */
    private const DUMMY_HASH = '$2y$10$zverZPiDcrDrzyeGJi6XWe5lAB2y94Uyf1t/I1sLPwPOCVinso6K6';

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('email', $credentials['email'])->first();

        // Constant-time posture: always run a bcrypt check so unknown
        // emails don't answer measurably faster than wrong passwords
        // (prevents account-enumeration via timing).
        if (!$user) {
            Hash::check($credentials['password'], static::DUMMY_HASH);
            return response()->json(['message' => 'Invalid credentials.'], 401);
        }

        if (!Hash::check($credentials['password'], $user->password)) {
            return response()->json(['message' => 'Invalid credentials.'], 401);
        }

        if (!$user->is_active) {
            return response()->json(['message' => 'This account has been deactivated.'], 403);
        }

        // 2FA gate: no Sanctum token yet — the client must complete the
        // challenge at POST /api/auth/2fa/verify first.
        if ($user->totp_enabled) {
            $challenge = Crypt::encryptString(json_encode([
                'uid' => $user->id,
                // Single-use nonce: TwoFactorController::verify() marks the
                // jti consumed on first success, so a captured challenge
                // cannot be replayed within its 5-minute window.
                'jti' => Str::random(32),
                'exp' => now()->addMinutes(5)->timestamp,
            ]));

            return response()->json(['requires_2fa' => true, 'challenge' => $challenge], 202);
        }

        $token = $user->createToken('dashboard', ['*'], now()->addDays(static::tokenLifetimeDays()))->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => $user->toDashboardArray(),
        ]);
    }

    /**
     * Sign in with Google (Google Identity Services ID token).
     * Matches by Google-verified email; auto-provisions a new client
     * account + workspace on first sign-in. Throttled.
     * Returns same shape as login() plus is_new_account flag.
     */
    public function loginWithGoogle(Request $request, GoogleAuthService $google)
    {
        $data = $request->validate([
            'id_token' => ['required', 'string'],
        ]);

        $result = $google->verifyIdToken($data['id_token']);
        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], 401);
        }
        $claims = $result['claims'];

        // Google's email_verified must be true — we trust Google-verified emails only
        if (empty($claims['email_verified'])) {
            return response()->json(['message' => 'Google email not verified.'], 401);
        }

        $email = strtolower(trim($claims['email']));
        $user = User::where('email', $email)->first();
        $isNewAccount = false;

        if (!$user) {
            // Auto-provision a new client account + workspace on first Google sign-in.
            $isNewAccount = true;
            $name = trim($claims['name'] ?? '') ?: strtok($email, '@');

            $user = DB::transaction(function () use ($email, $name) {
                $newUser = User::create([
                    'name' => $name,
                    'email' => $email,
                    'password' => Str::random(48),
                    'role' => 'client',
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);

                $workspace = Workspace::create([
                    'name' => $name."'s Store",
                    'slug' => $this->uniqueWorkspaceSlug($name),
                ]);

                ProductSource::create([
                    'workspace_id' => $workspace->id,
                    'name' => $workspace->name.' Catalog',
                    'type' => 'manual',
                    'config' => ['catalog' => []],
                    'knowledge_base' => [],
                ]);

                $newUser->update(['workspace_id' => $workspace->id]);

                return $newUser->fresh();
            });

            Log::info('Google sign-in auto-provisioned client account', [
                'user_id' => $user->id,
                'email' => $email,
            ]);
        }

        if (!$user->is_active) {
            return response()->json(['message' => 'This account has been deactivated.'], 403);
        }

        // 2FA gate (same as password login)
        if ($user->totp_enabled) {
            $challenge = Crypt::encryptString(json_encode([
                'uid' => $user->id,
                'jti' => Str::random(32),
                'exp' => now()->addMinutes(5)->timestamp,
            ]));

            return response()->json(['requires_2fa' => true, 'challenge' => $challenge], 202);
        }

        $token = $user->createToken('dashboard', ['*'], now()->addDays(static::tokenLifetimeDays()))->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => $user->toDashboardArray(),
            'is_new_account' => $isNewAccount,
        ]);
    }

    /**
     * Unique slug for an auto-provisioned workspace.
     */
    protected function uniqueWorkspaceSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'store';
        $slug = $base;
        $i = 2;
        while (Workspace::where('slug', $slug)->exists()) {
            $slug = $base.'-'.$i;
            $i++;
        }
        return $slug;
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }

    public function me(Request $request)
    {
        return response()->json(['user' => $request->user()->toDashboardArray()]);
    }

    /**
     * Change the current user's password.
     * Throttled (5/min). 422 when the current password is wrong.
     */
    public function password(Request $request)
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'new_password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $user = $request->user();

        if (!Hash::check($data['current_password'], $user->password)) {
            return response()->json(['message' => 'Current password is incorrect.'], 422);
        }

        $user->update(['password' => $data['new_password']]);

        return response()->json(['ok' => true]);
    }

    /** Update the current user's name/email. */
    public function profile(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
        ]);

        $user->update($data);

        return response()->json(['user' => $user->fresh()->toDashboardArray()]);
    }

    /**
     * Public. ALWAYS returns {ok:true} so account existence can't be
     * enumerated. Stores a sha256-hashed single-use token (60-min expiry)
     * and emails the reset link best-effort.
     */
    public function forgotPassword(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);

        $user = User::where('email', $data['email'])->first();

        if ($user && $user->is_active) {
            $token = Str::random(64);

            DB::table('password_resets')->updateOrInsert(
                ['email' => $user->email],
                ['token' => hash('sha256', $token), 'created_at' => now()]
            );

            try {
                Mail::to($user->email)->send(new PasswordResetMail($user, $token));
            } catch (\Throwable $e) {
                Log::warning('thunderbot.auth.reset_mail_failed', [
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Public. Consumes the reset token (deleted after use) and sets the
     * new password. Expired or unknown tokens → 422.
     */
    public function resetPassword(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'token' => ['required', 'string', 'max:128'],
            'new_password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $row = DB::table('password_resets')->where('email', $data['email'])->first();

        if (!$row || !hash_equals((string) $row->token, hash('sha256', $data['token']))) {
            return response()->json(['message' => 'Invalid or expired reset token.'], 422);
        }

        if ($row->created_at && now()->diffInMinutes($row->created_at, true) > 60) {
            DB::table('password_resets')->where('email', $data['email'])->delete();

            return response()->json(['message' => 'Invalid or expired reset token.'], 422);
        }

        $user = User::where('email', $data['email'])->first();
        if ($user) {
            $user->update(['password' => $data['new_password']]);
        }

        DB::table('password_resets')->where('email', $data['email'])->delete();

        return response()->json(['ok' => true]);
    }

    /**
     * Sanctum token lifetime in days, from the platform setting
     * (token_lifetime_days, default 90). Clamped to 1–365.
     */
    public static function tokenLifetimeDays(): int
    {
        return max(1, min(365, (int) PlatformSetting::get('token_lifetime_days', 90)));
    }
}
