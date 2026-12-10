<?php

namespace App\Staff;

use App\Models\OrganizationMembership;
use App\Models\StaffInvitation;
use App\Models\StaffInvitationDelivery;
use App\Models\StaffSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

final class Invitations
{
    public function __construct(private PortalAccess $access) {}

    public function prepare(User $actor, Scope $scope, array $input, bool $reusePending = false): StaffInvitation
    {
        $this->requireSupervisor($actor);
        $scope->identity();
        $data = Validator::make($input, ['name' => 'required|string|max:120', 'email' => 'required|email:rfc|max:254'])->validate();
        $email = strtolower($data['email']);
        $target = $this->findAccount($email);
        abort_unless($this->access->isStaffAccount($target ?? new User(['name' => $data['name'], 'email' => $email])),
            422, 'Choose an eligible individual staff account.');

        return DB::transaction(function () use ($actor, $scope, $data, $email, $target, $reusePending) {
            if ($target) {
                $target = User::whereKey($target->id)->lockForUpdate()->firstOrFail();
                abort_unless($this->access->isStaffAccount($target) && $target->id !== $actor->id, 422, 'Choose an eligible individual staff account.');
                $active = OrganizationMembership::where('user_id', $target->id)->where($scope->keys())->whereNull('revoked_at')->exists();
                abort_if($active, 409, 'An active assignment already exists.');
            }
            $key = hash('sha256', $scope->kind.':'.$scope->id.':'.$email);
            $invitation = StaffInvitation::firstOrCreate(['pending_key' => $key], $scope->keys() + [
                'name' => $data['name'],
                'email' => $email,
                'target_user_id' => $target?->id,
                'issued_by' => $actor->id,
            ]);
            if (! $invitation->wasRecentlyCreated) {
                abort_unless($reusePending, 409, 'A pending invitation already exists. Reissue or revoke it.');

                return $invitation;
            }
            $this->audit($actor, 'invitation.prepared', $invitation);

            return $invitation;
        }, 3);
    }

    public function issueForPrivateHandoff(User $actor, string $id): string
    {
        $this->requireSupervisor($actor);

        return DB::transaction(function () use ($actor, $id) {
            $invite = $this->pending($id);
            abort_if($invite->deliveries()->exists(), 409, 'Use email delivery for this invitation.');

            return $this->issuePendingCode($actor, $invite);
        }, 3);
    }

    public function accept(string $token, ?StaffSession $session, array $input): array
    {
        return DB::transaction(function () use ($token, $session, $input) {
            $invite = $this->current($token, lock: true);
            $target = $this->matchingAccount($invite);
            if ($target !== null) {
                abort_unless($session?->audience === 'staff' && $session->user_id === $target->id, 403, 'Sign in to the invited account.');
                $target = User::whereKey($target->id)->lockForUpdate()->firstOrFail();
                abort_unless($this->access->isStaffAccount($target) && strtolower($target->email) === $invite->email, 403);
                abort_if(array_key_exists('password', $input) || array_key_exists('password_confirmation', $input), 422, 'Existing accounts keep their password.');
            } else {
                abort_if($session !== null, 403, 'Sign out before setting up a new account.');
                $password = Validator::make($input, [
                    'password' => ['required', 'string', 'min:12', 'max:72', 'confirmed', function ($field, $value, $fail) {
                        if (is_string($value) && strlen($value) > 72) {
                            $fail('Use at most 72 bytes.');
                        }
                    }],
                ])->validate()['password'];
                $target = User::createOrFirst(['email' => $invite->email], [
                    'name' => $invite->name,
                    'password' => Hash::make($password),
                ]);
                abort_unless($target->wasRecentlyCreated && $this->access->isStaffAccount($target), 409, 'Ask MPK to reissue the invitation.');
            }

            $scope = $invite->scope();
            $membership = OrganizationMembership::where('user_id', $target->id)->where($scope->keys())->lockForUpdate()->first();
            abort_if($membership && $membership->revoked_at === null, 409, 'Assignment already active.');
            $membership ??= new OrganizationMembership($scope->keys() + ['user_id' => $target->id]);
            $membership->fill([
                'role' => $scope->role(),
                'granted_by' => $invite->issued_by,
                'activated_at' => now(),
                'revoked_at' => null,
                'revoked_by' => null,
            ])->save();
            $invite->update(['consumed_at' => now(), 'token_digest' => null, 'pending_key' => null, 'target_user_id' => $target->id]);
            $this->audit($target, 'invitation.accepted', $invite, $membership);
            $session?->update(['revoked_at' => now()]);

            return ['membership_id' => $membership->id] + $this->access->issue($target);
        }, 3);
    }

    public function check(string $token, ?StaffSession $session): array
    {
        $invite = $this->current($token);
        $target = $this->matchingAccount($invite);
        $scope = $invite->scope();

        return [
            'institution' => ['kind' => $scope->kind, 'name' => $scope->identity()['name']],
            'role' => $scope->role(),
            'expires_at' => $invite->expires_at->toISOString(),
            'account' => match (true) {
                $target === null => 'new',
                $session?->audience === 'staff' && $session->user_id === $target->id => 'matched',
                default => 'sign_in',
            },
        ] + ($target === null ? ['email' => $invite->email] : []);
    }

    private function current(string $token, bool $lock = false): StaffInvitation
    {
        $query = StaffInvitation::where('token_digest', hash('sha256', $token));
        $invite = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($invite && $invite->pending_key && $invite->expires_at?->isFuture(), 404, 'Invitation unavailable.');

        return $invite;
    }

    private function matchingAccount(StaffInvitation $invite): ?User
    {
        $target = $this->findAccount($invite->email);
        abort_if($invite->target_user_id !== $target?->id, 409, 'Ask MPK to reissue the invitation for the existing account.');
        abort_if($target && ! $this->access->isStaffAccount($target), 403);

        return $target;
    }

    public function revokeInvitation(User $actor, string $id): void
    {
        $this->requireSupervisor($actor);
        DB::transaction(function () use ($actor, $id) {
            $invite = $this->pending($id);
            $this->invalidate($invite);
            $this->audit($actor, 'invitation.revoked', $invite);
        }, 3);
    }

    public function revokeMembership(User $actor, int $id): void
    {
        $this->requireSupervisor($actor);
        DB::transaction(function () use ($actor, $id) {
            $membership = OrganizationMembership::whereKey($id)->lockForUpdate()->firstOrFail();
            abort_if($membership->revoked_at, 409, 'Assignment already revoked.');
            $scope = $membership->school_id ? new Scope('school', $membership->school_id) : new Scope('foundation', $membership->foundation_id);
            $membership->update(['revoked_at' => now(), 'revoked_by' => $actor->id]);
            $this->audit($actor, 'membership.revoked', membership: $membership);
            $pending = StaffInvitation::where('target_user_id', $membership->user_id)->where($scope->keys())
                ->whereNotNull('pending_key')->lockForUpdate()->get();
            foreach ($pending as $invite) {
                $this->invalidate($invite);
                $this->audit($actor, 'invitation.revoked', $invite, $membership);
            }
        }, 3);
    }

    public function requireSupervisor(User $user): void
    {
        abort_unless($user->fresh()?->canManagePanelContent(), 403);
    }

    private function findAccount(string $email): ?User
    {
        $accounts = User::whereRaw('LOWER(email) = ?', [$email])->limit(2)->get();
        abort_if($accounts->count() > 1, 409, 'Ambiguous account identity. Contact MPK.');

        return $accounts->first();
    }

    public function pending(string $id): StaffInvitation
    {
        return StaffInvitation::whereKey($id)->whereNotNull('pending_key')->lockForUpdate()->firstOrFail();
    }

    public function issuePendingCode(User $actor, StaffInvitation $invite): string
    {
        $token = bin2hex(random_bytes(32));
        $action = $invite->token_digest ? 'invitation.reissued' : 'invitation.issued';
        $invite->update(['token_digest' => hash('sha256', $token), 'expires_at' => now()->addMinutes(30)]);
        $this->audit($actor, $action, $invite);

        return $token;
    }

    public function settleInterruptedDelivery(StaffInvitation $invite): ?StaffInvitationDelivery
    {
        $latest = $invite->latestDelivery()->first();
        if ($latest?->isInterrupted()) {
            $latest->update(['status' => 'failed', 'error_code' => 'delivery_interrupted']);
            $invite->update(['token_digest' => null, 'expires_at' => null]);
        }

        return $latest;
    }

    private function invalidate(StaffInvitation $invite): void
    {
        $invite->update(['revoked_at' => now(), 'pending_key' => null, 'token_digest' => null]);
    }

    private function audit(User $actor, string $action, ?StaffInvitation $invite = null, ?OrganizationMembership $membership = null): void
    {
        DB::table('staff_audit_events')->insert([
            'actor_id' => $actor->id,
            'action' => $action,
            'invitation_id' => $invite?->id,
            'membership_id' => $membership?->id,
            'created_at' => now(),
        ]);
    }
}
