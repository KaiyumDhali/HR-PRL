<?php

namespace App\Models;

class ServiceVisit extends BaseModel
{
    public function contract()
    {
        return $this->belongsTo(ServiceContract::class, 'service_contract_id');
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }
}
