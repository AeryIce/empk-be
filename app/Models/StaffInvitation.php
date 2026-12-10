<?php

namespace App\Models;

use App\Staff\Scope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class StaffInvitation extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $hidden = ['token_digest', 'pending_key'];

    protected $casts = ['expires_at' => 'datetime', 'consumed_at' => 'datetime', 'revoked_at' => 'datetime'];

    public function scope(): Scope
    {
        return $this->school_id ? new Scope('school', $this->school_id) : new Scope('foundation', $this->foundation_id);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(StaffInvitationDelivery::class, 'invitation_id');
    }

    public function latestDelivery(): HasOne
    {
        return $this->hasOne(StaffInvitationDelivery::class, 'invitation_id')->latestOfMany();
    }
}
