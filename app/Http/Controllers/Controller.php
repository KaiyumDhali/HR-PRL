<?php

namespace App\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

abstract class Controller
{
    protected function perPage(Request $request): int
    {
        return min(max((int) $request->query('per_page', 15), 1), 500);
    }

    protected function visible(Builder $query, Request $request, string $column = 'employee_id'): Builder
    {
        $ids = $request->user()->visibleEmployeeIds();

        return $ids === null ? $query : $query->whereIn($column, $ids);
    }
}
