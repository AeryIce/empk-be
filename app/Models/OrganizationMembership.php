<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrganizationMembership extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['activated_at' => 'datetime', 'revoked_at' => 'datetime'];
}
