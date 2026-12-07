<?php

namespace App\Policies;

use App\Models\OrganizationMembership;
use App\Models\StaffSession;
use App\Staff\Scope;

final class StaffScopePolicy
{
    public function requireMembership(StaffSession $session, Scope $scope, bool $lock = false): OrganizationMembership
    {
        abort_unless($session->audience === 'staff', 403);
        $query = OrganizationMembership::where('user_id', $session->user_id)
            ->where($scope->keys())->where('role', $scope->role())->whereNull('revoked_at');
        $membership = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($membership, 404);

        return $membership;
    }
}
