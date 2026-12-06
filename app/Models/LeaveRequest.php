<?php

namespace App\Models;

class LeaveRequest extends BaseModel
{
    protected $casts = ['approvals' => 'array'];

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function leaveType()
    {
        return $this->belongsTo(LeaveType::class);
    }
}
