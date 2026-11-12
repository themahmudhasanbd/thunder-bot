<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\ThunderBot\UddoktaPayService;

class UddoktaPayController extends Controller
{
    /**
     * Probe the currently configured UddoktaPay credentials.
     *
     * The API key is never included in the response.
     */
    public function testConnection(UddoktaPayService $pay)
    {
        return response()->json($pay->testConnection());
    }
}
