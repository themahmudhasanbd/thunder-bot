<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Services\ThunderBot\AnalyticsService;
use Illuminate\Http\Request;

class AnalyticsController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate([
            'range' => ['sometimes', 'integer', 'min:1', 'max:90'],
        ]);

        return response()->json(AnalyticsService::build(
            $request->user()->workspace->id,
            (int) ($data['range'] ?? 30)
        ));
    }

    public function usage(Request $request)
    {
        $data = $request->validate([
            'range' => ['sometimes', 'integer', 'min:1', 'max:90'],
        ]);

        return response()->json(AnalyticsService::usageStats(
            $request->user()->workspace->id,
            (int) ($data['range'] ?? 30)
        ));
    }
}
