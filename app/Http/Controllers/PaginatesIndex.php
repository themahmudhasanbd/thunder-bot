<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

/**
 * Shared ?page=&per_page= handling for index endpoints.
 * Defaults preserve each endpoint's historical page size; per_page is
 * capped at 100 everywhere.
 */
trait PaginatesIndex
{
    protected function perPage(Request $request, int $default = 20): int
    {
        return max(1, min(100, (int) $request->query('per_page', $default)));
    }
}
