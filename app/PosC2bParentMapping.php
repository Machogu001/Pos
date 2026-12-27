<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class PosC2bParentMapping extends Model
{
    protected $guarded = ['id'];

    public function location()
    {
        return $this->belongsTo(BusinessLocation::class, 'location_id');
    }
}
