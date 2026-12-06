<?php

use Illuminate\Support\Facades\Route;

// Serves the built React app (frontend/ -> public/app) in production.
Route::get('/{any?}', function () {
    $index = public_path('app/index.html');

    return file_exists($index)
        ? response()->file($index)
        : response('HR & Payroll API is running. Build the frontend with: cd frontend && npm run build', 200);
})->where('any', '^(?!api|up).*$');
