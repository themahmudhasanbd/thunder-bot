<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class QueueRetryTest extends TestCase
{
    use RefreshDatabase;

    private function adminToken(): string
    {
        $user = User::create([
            'name' => 'Admin', 'email' => 'admin@example.com',
            'password' => 'secret', 'role' => 'admin',
        ]);

        return $user->createToken('dashboard')->plainTextToken;
    }

    private function auth(string $token)
    {
        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    public function test_retry_unknown_id_returns_404(): void
    {
        $this->auth($this->adminToken())
            ->postJson('/api/admin/queue/retry/999999')
            ->assertNotFound();
    }

    public function test_retry_requeues_failed_job_by_numeric_id(): void
    {
        // Seed through the real failer (database-uuids driver): it takes the
        // UUID from the payload itself and a string exception, mirroring what
        // the worker stores on failure.
        $payload = json_encode(['uuid' => (string) Str::uuid(), 'probe' => 'retry-e2e']);
        $uuid = app('queue.failer')->log('database', 'default', $payload, 'boom');
        $id = DB::table('failed_jobs')->where('uuid', $uuid)->value('id');
        $this->assertNotNull($id);

        $this->auth($this->adminToken())
            ->postJson("/api/admin/queue/retry/{$id}")
            ->assertOk()
            ->assertJson(['message' => 'Job re-queued.']);

        // The failed row must be gone and the payload back on the queue.
        $this->assertDatabaseMissing('failed_jobs', ['uuid' => $uuid]);
        $this->assertSame(1, DB::table('jobs')->where('payload', 'like', '%retry-e2e%')->count());
    }

    public function test_client_cannot_retry_failed_job(): void
    {
        $user = User::create([
            'name' => 'Client', 'email' => 'client@example.com',
            'password' => 'secret', 'role' => 'client',
        ]);
        $token = $user->createToken('dashboard')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/admin/queue/retry/1')
            ->assertForbidden();
    }
}
