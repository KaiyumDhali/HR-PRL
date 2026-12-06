<?php

namespace App\Support;

use App\Models\AuditLog;

class Audit
{
    public static function log(string $action, ?string $subject = null): void
    {
        AuditLog::create(['user_id' => auth()->id(), 'action' => $action, 'subject' => $subject]);
    }
}
