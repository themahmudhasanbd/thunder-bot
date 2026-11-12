<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class HealthController extends Controller
{
    /** Public liveness check (no secrets, no auth). Throttled at the route. */
    public function check(Request $request)
    {
        $db = 'ok';
        $pending = null;
        $failed = null;

        try {
            DB::connection()->getPdo();
            $pending = DB::table('jobs')->count();
            $failed = DB::table('failed_jobs')->count();
        } catch (\Throwable $e) {
            $db = 'error';
        }

        return response()->json([
            'status' => $db === 'ok' ? 'ok' : 'degraded',
            'version' => config('app.version', '1.0.0'),
            'db' => $db,
            'queue_pending' => $pending,
            'queue_failed' => $failed,
        ], $db === 'ok' ? 200 : 503);
    }
}
