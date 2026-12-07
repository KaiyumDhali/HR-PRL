<?php

namespace App\Models;

class AccountGroup extends BaseModel
{
    public function parent()
    {
        return $this->belongsTo(AccountGroup::class);
    }

    public function children()
    {
        return $this->hasMany(AccountGroup::class, 'parent_id');
    }

    public function accounts()
    {
        return $this->hasMany(Account::class, 'group_id');
    }
}
