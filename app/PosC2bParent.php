<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class PosC2bParent extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['consumer_key', 'consumer_secret'];

    protected $casts = [
        'consumer_key' => 'encrypted',
        'consumer_secret' => 'encrypted',
        'registered_at' => 'datetime',
        'manually_registered_at' => 'datetime',
    ];

    public function mappings()
    {
        return $this->hasMany(PosC2bParentMapping::class, 'parent_id');
    }
}
