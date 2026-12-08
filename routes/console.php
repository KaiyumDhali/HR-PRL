<?php

use App\Models\Employee;
use App\Models\Promotion;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('hr:apply-separations', function () {
    // Close accounts of employees whose last working day has passed.
    $count = 0;
    Employee::whereNotNull('exit_date')->where('exit_date', '<=', now()->toDateString())->where('status', '!=', 'terminated')
        ->each(function (Employee $e) use (&$count) {
            $e->closeIfGone();
            $count++;
        });
    // Promotions whose effective date has arrived.
    Promotion::where('applied', false)->where('effective_date', '<=', now()->toDateString())->orderBy('effective_date')->get()
        ->each(function (Promotion $p) {
            $p->employee->update(array_filter($p->only(['department_id', 'designation_id', 'branch_id'])));
            $p->update(['applied' => true]);
        });
    $this->info("$count employee(s) closed.");
})->purpose('Close accounts of employees who have left');

Schedule::command('hr:apply-separations')->daily();

Artisan::command('db:backup {--keep=14 : How many backups to keep}', function () {
    $svc = app(\App\Services\BackupService::class);
    $name = $svc->create();
    $removed = $svc->prune(max((int) $this->option('keep'), 1));
    $this->info("Backup $name written; $removed old backup(s) removed.");
})->purpose('Write a database backup and prune old ones');

Schedule::command('db:backup')->dailyAt('02:00');
