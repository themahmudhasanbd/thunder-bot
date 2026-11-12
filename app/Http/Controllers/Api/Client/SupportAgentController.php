<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Services\ThunderBot\SupportAgentService;
use Illuminate\Http\Request;

class SupportAgentController extends Controller
{
    public function chat(Request $request, SupportAgentService $agent)
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
            'history' => ['sometimes', 'array', 'max:10'],
            'history.*.role' => ['sometimes', 'string', 'in:user,assistant'],
            'history.*.content' => ['sometimes', 'string', 'max:2000'],
        ]);

        return response()->json($agent->chat(
            $request->user()->workspace,
            $data['message'],
            $data['history'] ?? []
        ));
    }
}
