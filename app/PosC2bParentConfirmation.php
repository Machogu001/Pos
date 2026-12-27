<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class PosC2bParentConfirmation extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['paid_at' => 'datetime', 'assigned_at' => 'datetime'];

    public function parent()
    {
        return $this->belongsTo(PosC2bParent::class, 'parent_id');
    }
}
