<?php

namespace App\Models;

class ServiceContract extends BaseModel
{
    public function party()
    {
        return $this->belongsTo(Party::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function visits()
    {
        return $this->hasMany(ServiceVisit::class);
    }
}
