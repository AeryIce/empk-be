<?php

namespace App\Staff;

use App\Models\OrganizationMembership;
use App\Models\StaffInvitation;
use App\Models\StaffSession;
use App\Models\User;

final class PortalAccess
{
    public function isStaffAccount(User $user): bool
    {
        $reserved = array_filter(array_map('trim', explode(',', (string) config('staff.excluded_user_ids'))));
        $emailName = explode('@', $user->email, 2)[0];

        return $user->role === null && $user->panel_activated_at === null
            && ! in_array((string) $user->getKey(), $reserved, true)
            && ! in_array('adminmpkkaj', array_map(
                fn (string $value) => preg_replace('/[^a-z0-9]/', '', strtolower($value)),
                [$user->name, $emailName],
            ), true);
    }

    public function audience(User $user): ?string
    {
        if ($user->canManagePanelContent()) {
            return 'supervisor';
        }

        return $this->isStaffAccount($user) ? 'staff' : null;
    }

    public function canStartSession(User $user): bool
    {
        return match ($this->audience($user)) {
            'supervisor' => true,
            'staff' => OrganizationMembership::where('user_id', $user->id)->whereNull('revoked_at')->exists()
                || StaffInvitation::where('target_user_id', $user->id)->whereNotNull('pending_key')->exists(),
            default => false,
        };
    }

    public function issue(User $user): array
    {
        $token = bin2hex(random_bytes(32));
        $csrf = bin2hex(random_bytes(32));
        $session = StaffSession::create([
            'user_id' => $user->id,
            'audience' => $this->audience($user),
            'token_digest' => hash('sha256', $token),
            'csrf_digest' => hash('sha256', $csrf),
            'expires_at' => now()->addMinutes(30),
        ]);

        return [
            'token' => $token,
            'csrf' => $csrf,
            'expires_at' => $session->expires_at->toISOString(),
            'user' => ['id' => $user->id, 'name' => $user->name, 'audience' => $session->audience],
        ];
    }

    public function authenticate(?string $token): ?StaffSession
    {
        if (! preg_match('/\A[a-f0-9]{64}\z/', $token ?? '')) {
            return null;
        }

        $session = StaffSession::with('user')->where('token_digest', hash('sha256', $token))
            ->whereNull('revoked_at')->where('expires_at', '>', now())->first();

        return $session && $session->user && $this->audience($session->user) === $session->audience ? $session : null;
    }

    public function guestCsrf(): string
    {
        $challenge = now()->timestamp.'.'.bin2hex(random_bytes(32));

        return $challenge.'.'.hash_hmac('sha256', 'staff-guest:'.$challenge, config('staff.bff_key'));
    }

    public function validGuestCsrf(string $csrf): bool
    {
        if (! preg_match('/\A(\d{10})\.([a-f0-9]{64})\.([a-f0-9]{64})\z/', $csrf, $parts)) {
            return false;
        }
        $age = now()->timestamp - (int) $parts[1];

        return $age >= 0 && $age <= 600
            && hash_equals(hash_hmac('sha256', 'staff-guest:'.$parts[1].'.'.$parts[2], config('staff.bff_key')), $parts[3]);
    }
}
