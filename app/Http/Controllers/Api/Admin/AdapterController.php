<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\ThunderBot\ProductSourceRegistry;
use Illuminate\Support\Str;

/** Lists the product-source backend types the platform supports. */
class AdapterController extends Controller
{
    public function index()
    {
        $adapters = collect(ProductSourceRegistry::supportedTypes())
            ->map(fn (string $type) => [
                'type' => $type,
                'label' => Str::headline(str_replace('_', ' ', $type)),
            ])
            ->values();

        return response()->json(['data' => $adapters]);
    }
}
