<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Controllers only ever pass validated data, so models stay unguarded. */
abstract class BaseModel extends Model
{
    protected $guarded = [];
}
