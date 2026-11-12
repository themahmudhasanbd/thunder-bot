<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\ThunderBot\AnalyticsService;
use Illuminate\Http\Request;

class AnalyticsController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate([
            'range' => ['sometimes', 'integer', 'min:1', 'max:90'],
            'workspace_id' => ['sometimes', 'uuid', 'exists:workspaces,id'],
        ]);

        return response()->json(AnalyticsService::build(
            $data['workspace_id'] ?? null,
            (int) ($data['range'] ?? 30)
        ));
    }

    public function usage(Request $request)
    {
        $data = $request->validate([
            'range' => ['sometimes', 'integer', 'min:1', 'max:90'],
            'workspace_id' => ['sometimes', 'uuid', 'exists:workspaces,id'],
        ]);

        return response()->json(AnalyticsService::usageStats(
            $data['workspace_id'] ?? null,
            (int) ($data['range'] ?? 30)
        ));
    }
}
