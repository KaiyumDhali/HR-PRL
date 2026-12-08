<?php

namespace App\Http\Controllers;

use App\Services\BackupService;
use App\Support\Audit;

class BackupController extends Controller
{
    public function __construct(private BackupService $svc) {}

    public function index()
    {
        return ['data' => $this->svc->list()];
    }

    public function store()
    {
        $name = $this->svc->create();
        Audit::log('backup.create', $name);

        return response()->json(['name' => $name], 201);
    }

    public function download(string $name)
    {
        Audit::log('backup.download', $name);

        return $this->svc->disk()->download($this->svc->path($name));
    }

    public function destroy(string $name)
    {
        $this->svc->disk()->delete($this->svc->path($name));
        Audit::log('backup.delete', $name);

        return response()->noContent();
    }
}
