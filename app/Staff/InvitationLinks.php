<?php

namespace App\Staff;

use App\Models\StaffInvitation;
use App\Models\StaffInvitationDelivery;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class InvitationLinks
{
    public function __construct(private Invitations $invites) {}

    public function create(User $actor, Scope $scope, array $input, string $key): array
    {
        $this->invites->requireSupervisor($actor);
        $portal = $this->portal();

        return DB::transaction(function () use ($actor, $scope, $input, $key, $portal) {
            $previous = StaffInvitation::where($scope->keys())->where('email', strtolower($input['email']))
                ->whereHas('deliveries', fn ($query) => $query->where('request_digest', $this->requestDigest($key))
                    ->where('status', StaffInvitationDelivery::MANUAL_LINK))->with('latestDelivery')->first();
            if ($previous !== null) {
                return [$previous, null];
            }
            $prepared = $this->invites->prepare($actor, $scope, $input, reusePending: true);
            $invite = $this->invites->pending($prepared->id);
            $latest = $invite->latestDelivery;
            $this->requireLinkChannel($invite, $latest);

            if ($latest !== null) {
                return [$invite, null];
            }

            return $this->issue($actor, $invite, $key, $portal);
        }, 3);
    }

    public function replace(User $actor, string $id, int $version, string $key): array
    {
        $this->invites->requireSupervisor($actor);
        $portal = $this->portal();

        return DB::transaction(function () use ($actor, $id, $version, $key, $portal) {
            $invite = $this->invites->pending($id);
            $latest = $invite->latestDelivery;
            $this->requireLinkChannel($invite, $latest);
            $digest = $this->requestDigest($key);
            if ($invite->deliveries()->where('request_digest', $digest)->exists()) {
                return [$invite, null];
            }
            abort_unless($latest?->id === $version, 409, 'Reload the current invitation link version.');

            return $this->issue($actor, $invite, $key, $portal);
        }, 3);
    }

    private function issue(User $actor, StaffInvitation $invite, string $key, string $portal): array
    {
        $code = $this->invites->issuePendingCode($actor, $invite);
        // Record the operation and its version. The link itself is returned once and never retained.
        $invite->setRelation('latestDelivery', $invite->deliveries()->create([
            'requested_by' => $actor->id,
            'request_digest' => $this->requestDigest($key),
            'status' => StaffInvitationDelivery::MANUAL_LINK,
        ]));

        return [$invite, $portal.'#token='.$code];
    }

    private function requireLinkChannel(StaffInvitation $invite, ?StaffInvitationDelivery $latest): void
    {
        $available = $latest === null
            ? $invite->token_digest === null
            : $latest->status === StaffInvitationDelivery::MANUAL_LINK;
        abort_unless($available, 409, 'Revoke the previous invitation before changing its delivery channel.');
    }

    private function requestDigest(string $key): string
    {
        return hash('sha256', 'manual-link:'.$key);
    }

    private function portal(): string
    {
        $origin = (string) config('staff.origin');
        $parts = parse_url($origin) ?: [];
        abort_unless(filter_var($origin, FILTER_VALIDATE_URL) && ($parts['scheme'] ?? null) === 'https'
            && ! array_intersect(['user', 'pass', 'path', 'query', 'fragment'], array_keys($parts)), 503);

        return $origin.'/portal/undangan';
    }
}
