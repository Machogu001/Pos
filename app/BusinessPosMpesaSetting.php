<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class BusinessPosMpesaSetting extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['consumer_key', 'consumer_secret', 'passkey'];

    protected $casts = [
        'enabled' => 'boolean',
        'use_child_paybills' => 'boolean',
        'consumer_key' => 'encrypted',
        'consumer_secret' => 'encrypted',
        'passkey' => 'encrypted',
    ];
}
