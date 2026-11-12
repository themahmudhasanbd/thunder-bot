<?php

namespace Tests\Feature;

use App\Mail\PasswordResetMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * Account & auth: password change, profile, forgot/reset password,
 * TOTP 2FA (setup/confirm/challenge/verify/backup codes/disable),
 * personal API tokens.
 */
class AccountSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $overrides = []): User
    {
        return User::create(array_merge([
            'name' => 'Test User',
            'email' => 'user@example.com',
            'password' => 'old-password-123',
            'role' => 'client',
        ], $overrides));
    }

    /**
     * Per-request Authorization headers. We deliberately avoid withHeader()
     * here: its default headers leak into later "public" calls in the same
     * test (e.g. the 2FA login-challenge flow) and pollute throttle buckets.
     */
    private function auth(User $user): array
    {
        return ['Authorization' => 'Bearer '.$user->createToken('dashboard')->plainTextToken];
    }

    /**
     * Drop any guard-cached user so following calls are truly public.
     * Laravel reuses the app (and its singleton Sanctum guard) across HTTP
     * calls within one test: after an authenticated request, $request->user()
     * keeps returning that user even for header-less "public" calls, which
     * makes them share the authenticated throttle bucket. Production is
     * unaffected (fresh app per request); this is test-hygiene only.
     */
    private function asGuest(): void
    {
        $this->app['auth']->forgetGuards();
    }

    // -------------------------------------------------- password change

    public function test_password_change_succeeds_with_correct_current(): void
    {
        $user = $this->user();

        $this->postJson('/api/auth/password', [
            'current_password' => 'old-password-123',
            'new_password' => 'brand-new-password-1',
            'new_password_confirmation' => 'brand-new-password-1',
        ], $this->auth($user))->assertOk()->assertJson(['ok' => true]);

        $this->assertTrue(Hash::check('brand-new-password-1', $user->fresh()->password));
    }

    public function test_password_change_rejects_wrong_current_password(): void
    {
        $user = $this->user();

        $this->postJson('/api/auth/password', [
            'current_password' => 'not-the-password',
            'new_password' => 'brand-new-password-1',
            'new_password_confirmation' => 'brand-new-password-1',
        ], $this->auth($user))->assertStatus(422);

        $this->assertTrue(Hash::check('old-password-123', $user->fresh()->password));
    }

    public function test_password_change_validates_length_and_confirmation(): void
    {
        $user = $this->user();

        $this->postJson('/api/auth/password', [
            'current_password' => 'old-password-123',
            'new_password' => 'short',
            'new_password_confirmation' => 'short',
        ], $this->auth($user))->assertStatus(422)->assertJsonValidationErrors(['new_password']);

        $this->postJson('/api/auth/password', [
            'current_password' => 'old-password-123',
            'new_password' => 'brand-new-password-1',
            'new_password_confirmation' => 'different',
        ], $this->auth($user))->assertStatus(422)->assertJsonValidationErrors(['new_password']);
    }

    // -------------------------------------------------- profile

    public function test_profile_update(): void
    {
        $user = $this->user();

        $this->putJson('/api/auth/profile', [
            'name' => 'New Name',
            'email' => 'new@example.com',
        ], $this->auth($user))->assertOk()
            ->assertJsonPath('user.name', 'New Name')
            ->assertJsonPath('user.email', 'new@example.com');

        $this->assertDatabaseHas('users', ['id' => $user->id, 'name' => 'New Name']);
    }

    public function test_profile_email_must_be_unique_except_self(): void
    {
        $this->user(['email' => 'taken@example.com']);
        $user = $this->user(['email' => 'me@example.com']);

        // Keeping your own email is fine.
        $this->putJson('/api/auth/profile', [
            'name' => 'Me', 'email' => 'me@example.com',
        ], $this->auth($user))->assertOk();

        // Someone else's email is not.
        $this->putJson('/api/auth/profile', [
            'name' => 'Me', 'email' => 'taken@example.com',
        ], $this->auth($user))->assertStatus(422)->assertJsonValidationErrors(['email']);
    }

    // -------------------------------------------------- forgot / reset

    public function test_forgot_password_always_returns_ok_without_enumeration(): void
    {
        $this->postJson('/api/auth/forgot-password', ['email' => 'ghost@example.com'])
            ->assertOk()->assertJson(['ok' => true]);

        $this->assertDatabaseMissing('password_resets', ['email' => 'ghost@example.com']);
    }

    public function test_forgot_password_stores_sha256_hashed_token(): void
    {
        Mail::fake();
        $user = $this->user();

        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])
            ->assertOk()->assertJson(['ok' => true]);

        /** @var PasswordResetMail $mail */
        $mail = null;
        Mail::assertSent(PasswordResetMail::class, function ($m) use (&$mail) {
            $mail = $m;

            return true;
        });
        $this->assertNotEmpty($mail->token);

        $row = DB::table('password_resets')->where('email', $user->email)->first();
        $this->assertNotNull($row);
        $this->assertSame(hash('sha256', $mail->token), $row->token);
        $this->assertNotSame($mail->token, $row->token);
    }

    public function test_reset_password_with_valid_token(): void
    {
        Mail::fake();
        $user = $this->user();
        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertOk();

        $token = null;
        Mail::assertSent(PasswordResetMail::class, function ($m) use (&$token) {
            $token = $m->token;

            return true;
        });

        $this->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'token' => $token,
            'new_password' => 'reset-new-password-1',
            'new_password_confirmation' => 'reset-new-password-1',
        ])->assertOk()->assertJson(['ok' => true]);

        $this->assertTrue(Hash::check('reset-new-password-1', $user->fresh()->password));
        // Token is single-use.
        $this->assertDatabaseMissing('password_resets', ['email' => $user->email]);
    }

    public function test_reset_password_rejects_expired_token(): void
    {
        $user = $this->user();
        DB::table('password_resets')->insert([
            'email' => $user->email,
            'token' => hash('sha256', 'raw-token-value'),
            'created_at' => now()->subMinutes(61),
        ]);

        $this->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'token' => 'raw-token-value',
            'new_password' => 'reset-new-password-1',
            'new_password_confirmation' => 'reset-new-password-1',
        ])->assertStatus(422);

        $this->assertTrue(Hash::check('old-password-123', $user->fresh()->password));
        $this->assertDatabaseMissing('password_resets', ['email' => $user->email]);
    }

    public function test_reset_password_rejects_wrong_token(): void
    {
        $user = $this->user();
        DB::table('password_resets')->insert([
            'email' => $user->email,
            'token' => hash('sha256', 'the-real-token'),
            'created_at' => now(),
        ]);

        $this->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'token' => 'wrong-token',
            'new_password' => 'reset-new-password-1',
            'new_password_confirmation' => 'reset-new-password-1',
        ])->assertStatus(422);

        $this->assertTrue(Hash::check('old-password-123', $user->fresh()->password));
    }

    // -------------------------------------------------- 2FA

    private function enable2fa(User $user): array
    {
        $setup = $this->postJson('/api/auth/2fa/setup', [], $this->auth($user))->assertOk();

        $secret = $user->fresh()->totp_secret;
        $this->assertNotEmpty($secret);
        $this->assertFalse((bool) $user->fresh()->totp_enabled);

        $code = (new Google2FA())->getCurrentOtp($secret);
        $this->postJson('/api/auth/2fa/confirm', ['code' => $code], $this->auth($user))
            ->assertOk()->assertJson(['totp_enabled' => true]);

        $this->asGuest();

        return [$setup->json('backup_codes'), $secret];
    }

    public function test_2fa_setup_returns_uri_qr_and_backup_codes(): void
    {
        $user = $this->user();

        $response = $this->postJson('/api/auth/2fa/setup', [], $this->auth($user))->assertOk();

        $response->assertJsonStructure(['otpauth_uri', 'qr_svg', 'backup_codes']);
        $this->assertStringStartsWith('otpauth://totp/', $response->json('otpauth_uri'));
        $this->assertStringContainsString('<svg', $response->json('qr_svg'));
        $this->assertCount(8, $response->json('backup_codes'));
        // Not enabled until confirmed.
        $this->assertFalse((bool) $user->fresh()->totp_enabled);
    }

    public function test_2fa_confirm_rejects_wrong_code(): void
    {
        $user = $this->user();
        $this->postJson('/api/auth/2fa/setup', [], $this->auth($user))->assertOk();

        $this->postJson('/api/auth/2fa/confirm', ['code' => '000000'], $this->auth($user))
            ->assertStatus(422);

        $this->assertFalse((bool) $user->fresh()->totp_enabled);
    }

    public function test_login_returns_202_challenge_when_2fa_enabled(): void
    {
        $user = $this->user();
        [$codes, $secret] = $this->enable2fa($user);

        $response = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'old-password-123',
        ]);

        $response->assertStatus(202)
            ->assertJson(['requires_2fa' => true])
            ->assertJsonStructure(['challenge']);
        $this->assertArrayNotHasKey('token', $response->json());
    }

    public function test_2fa_verify_exchanges_challenge_for_token(): void
    {
        $user = $this->user();
        [$codes, $secret] = $this->enable2fa($user);

        $challenge = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'old-password-123',
        ])->assertStatus(202)->json('challenge');

        $code = (new Google2FA())->getCurrentOtp($secret);

        $this->postJson('/api/auth/2fa/verify', [
            'challenge' => $challenge,
            'code' => $code,
        ])->assertOk()
            ->assertJsonStructure(['token', 'user'])
            ->assertJsonPath('user.email', $user->email);
    }

    public function test_2fa_verify_rejects_wrong_code(): void
    {
        $user = $this->user();
        $this->enable2fa($user);

        $challenge = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'old-password-123',
        ])->assertStatus(202)->json('challenge');

        $this->postJson('/api/auth/2fa/verify', [
            'challenge' => $challenge,
            'code' => '000000',
        ])->assertStatus(422)->assertJsonMissing(['token']);
    }

    public function test_2fa_backup_code_works_once_then_is_consumed(): void
    {
        $user = $this->user();
        [$codes, $secret] = $this->enable2fa($user);
        $backup = $codes[0];

        $login = function () use ($user) {
            return $this->postJson('/api/login', [
                'email' => $user->email,
                'password' => 'old-password-123',
            ])->assertStatus(202)->json('challenge');
        };

        $this->postJson('/api/auth/2fa/verify', [
            'challenge' => $login(),
            'code' => $backup,
        ])->assertOk()->assertJsonStructure(['token']);

        // Same backup code is now spent.
        $this->postJson('/api/auth/2fa/verify', [
            'challenge' => $login(),
            'code' => $backup,
        ])->assertStatus(422);
    }

    public function test_2fa_disable_clears_secret_and_codes(): void
    {
        $user = $this->user();
        [$codes, $secret] = $this->enable2fa($user);

        $code = (new Google2FA())->getCurrentOtp($secret);
        $this->postJson('/api/auth/2fa/disable', ['code' => $code], $this->auth($user))
            ->assertOk()->assertJson(['totp_enabled' => false]);

        $fresh = $user->fresh();
        $this->assertFalse((bool) $fresh->totp_enabled);
        $this->assertNull($fresh->totp_secret);
        $this->assertNull($fresh->totp_backup_codes);

        // Login is back to the plain token flow.
        $this->asGuest();
        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'old-password-123',
        ])->assertOk()->assertJsonStructure(['token']);
    }

    public function test_2fa_regenerate_backup_codes(): void
    {
        $user = $this->user();
        [$codes] = $this->enable2fa($user);

        $response = $this->postJson('/api/auth/2fa/backup-codes/regenerate', [], $this->auth($user))
            ->assertOk()
            ->assertJsonStructure(['backup_codes']);

        $new = $response->json('backup_codes');
        $this->assertCount(8, $new);
        $this->assertEmpty(array_intersect($codes, $new));

        // An old code no longer works at the verify gate.
        $this->asGuest();
        $challenge = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'old-password-123',
        ])->assertStatus(202)->json('challenge');

        $this->postJson('/api/auth/2fa/verify', [
            'challenge' => $challenge,
            'code' => $codes[0],
        ])->assertStatus(422);
    }

    // -------------------------------------------------- personal tokens

    public function test_tokens_index_never_exposes_plaintext(): void
    {
        $user = $this->user();
        $headers = $this->auth($user);
        $this->postJson('/api/auth/tokens', ['name' => 'ci'], $headers)->assertCreated();

        $response = $this->getJson('/api/auth/tokens', $headers)->assertOk();
        $tokens = $response->json('tokens');
        $this->assertCount(2, $tokens); // dashboard token from auth() + the new one
        foreach ($tokens as $t) {
            $this->assertArrayNotHasKey('token', $t);
        }
        $this->assertSame('ci', collect($tokens)->firstWhere('name', 'ci')['name']);
    }

    public function test_tokens_store_returns_plaintext_once_with_expiry(): void
    {
        $user = $this->user();

        $response = $this->postJson('/api/auth/tokens', [
            'name' => 'deploy',
            'expires_in_days' => 30,
        ], $this->auth($user))->assertCreated();

        $this->assertNotEmpty($response->json('token'));
        $expiresAt = \Carbon\Carbon::parse($response->json('expires_at'));
        $this->assertTrue($expiresAt->isFuture());
        $this->assertLessThanOrEqual(31, now()->diffInDays($expiresAt, true));
    }

    public function test_tokens_store_rejects_too_long_expiry(): void
    {
        $user = $this->user();

        $this->postJson('/api/auth/tokens', [
            'name' => 'x', 'expires_in_days' => 400,
        ], $this->auth($user))->assertStatus(422)->assertJsonValidationErrors(['expires_in_days']);
    }

    public function test_tokens_destroy_revokes(): void
    {
        $user = $this->user();
        $headers = $this->auth($user);
        $id = $this->postJson('/api/auth/tokens', ['name' => 'temp'], $headers)
            ->assertCreated()->json('id');

        $this->deleteJson('/api/auth/tokens/'.$id, [], $headers)->assertNoContent();
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $id]);

        $this->deleteJson('/api/auth/tokens/'.$id, [], $headers)->assertNotFound();
    }
}
