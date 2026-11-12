<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesIndex;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

class QueueController extends Controller
{
    use PaginatesIndex;

    public function index(Request $request)
    {
        $failed = DB::table('failed_jobs')
            ->orderByDesc('failed_at')
            ->paginate($this->perPage($request, 25));

        return response()->json([
            'pending' => DB::table('jobs')->count(),
            'failed' => $failed->getCollection()->map(fn ($job) => [
                'id' => $job->id,
                'uuid' => $job->uuid,
                'queue' => $job->queue,
                'connection' => $job->connection,
                'exception' => mb_substr((string) $job->exception, 0, 500),
                'failed_at' => $job->failed_at,
            ])->values(),
            'meta' => [
                'current_page' => $failed->currentPage(),
                'last_page' => $failed->lastPage(),
                'per_page' => $failed->perPage(),
                'total' => $failed->total(),
            ],
        ]);
    }

    public function retry(Request $request, $id)
    {
        $job = DB::table('failed_jobs')->where('id', $id)->first();
        if (!$job) {
            return response()->json(['message' => 'Failed job not found.'], 404);
        }

        // The database-uuids failer addresses jobs by UUID, not numeric id:
        // passing the numeric id makes queue:retry silently do nothing.
        $identifier = config('queue.failed.driver') === 'database-uuids' && !empty($job->uuid)
            ? $job->uuid
            : $job->id;

        Artisan::call('queue:retry', ['id' => (string) $identifier]);

        return response()->json(['message' => 'Job re-queued.']);
    }
}
