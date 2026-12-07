<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrganizationProfile extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['draft' => 'array', 'version' => 'integer'];

    public function revisions(): HasMany
    {
        return $this->hasMany(ProfileRevision::class, 'profile_id');
    }
}
