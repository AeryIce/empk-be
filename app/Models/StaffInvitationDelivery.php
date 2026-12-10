<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StaffInvitationDelivery extends Model
{
    public const MANUAL_LINK = 'manual_link';

    protected $guarded = ['id'];

    protected $hidden = ['request_digest'];

    protected $casts = ['provider_accepted_at' => 'datetime'];

    public function isInterrupted(): bool
    {
        return $this->status === 'sending' && $this->created_at->lte(now()->subMinutes(3));
    }

    public function summary(): array
    {
        $interrupted = $this->isInterrupted();

        return [
            'status' => $interrupted ? 'failed' : $this->status,
            'error' => $interrupted ? 'delivery_interrupted' : $this->error_code,
            'attempted_at' => $this->created_at->toISOString(),
            'provider_accepted_at' => $this->provider_accepted_at?->toISOString(),
        ];
    }
}
