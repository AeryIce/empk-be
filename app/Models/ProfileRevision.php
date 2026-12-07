<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProfileRevision extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['submit_key_digest'];

    protected $casts = ['snapshot' => 'array'];
}
