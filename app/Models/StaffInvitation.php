<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class StaffInvitation extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $hidden = ['token_digest', 'pending_key'];

    protected $casts = ['expires_at' => 'datetime', 'consumed_at' => 'datetime', 'revoked_at' => 'datetime'];
}
