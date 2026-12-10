<?php

namespace App\Http\Controllers\Staff;

use App\Models\StaffInvitation;
use App\Staff\InvitationEmailDelivery;
use App\Staff\Invitations;
use App\Staff\Scope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class InvitationController
{
    public function index(): JsonResponse
    {
        return response()->json(StaffInvitation::with('latestDelivery')->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(25)->through(fn (StaffInvitation $invite) => $this->summary($invite)));
    }

    public function store(Request $request, Invitations $invites, InvitationEmailDelivery $email): JsonResponse
    {
        $input = $request->validate([
            'kind' => 'required|in:school,foundation',
            'id' => 'required|integer|min:1',
            'role' => 'sometimes|in:school_admin,foundation_admin',
            'send' => 'sometimes|boolean',
        ]);
        $scope = new Scope($input['kind'], $input['id']);
        abort_if(isset($input['role']) && $input['role'] !== $scope->role(), 422, 'The staff role must match the scope.');
        $send = (bool) ($input['send'] ?? false);
        $key = $send ? $this->sendKey($request) : null;
        $actor = $request->attributes->get('staff_session')->user;
        $invite = $invites->prepare($actor, $scope, $request->json()->all(), reusePending: $send);
        $created = $invite->wasRecentlyCreated;
        if ($send) {
            $invite = $email->send($actor, $invite->id, $key);
        }

        return response()->json($this->summary($invite), $created ? 201 : 200);
    }

    public function send(Request $request, string $invitation, InvitationEmailDelivery $email): JsonResponse
    {
        $input = $request->validate(['resend' => 'sometimes|boolean']);
        $invite = $email->send($request->attributes->get('staff_session')->user, $invitation, $this->sendKey($request), (bool) ($input['resend'] ?? false));
        $result = $this->summary($invite);

        return response()->json($result, $result['email_delivery']['status'] === 'sending' ? 202 : 200);
    }

    public function accept(Request $request, Invitations $invites): JsonResponse
    {
        $input = $request->validate(['token' => 'required|string|regex:/\A[a-f0-9]{64}\z/']);

        return response()->json($invites->accept($input['token'], $request->attributes->get('staff_session'), $request->json()->all()), 201);
    }

    public function revoke(Request $request, string $invitation, Invitations $invites): JsonResponse
    {
        $invites->revokeInvitation($request->attributes->get('staff_session')->user, $invitation);

        return response()->json(null, 204);
    }

    public function revokeMembership(Request $request, int $membership, Invitations $invites): JsonResponse
    {
        $invites->revokeMembership($request->attributes->get('staff_session')->user, $membership);

        return response()->json(null, 204);
    }

    private function sendKey(Request $request): string
    {
        $key = (string) $request->header('Idempotency-Key');
        abort_unless(preg_match('/\A[a-zA-Z0-9_-]{16,80}\z/', $key), 422, 'Provide an idempotency key.');

        return $key;
    }

    private function summary(StaffInvitation $invite): array
    {
        $scope = $invite->scope();
        $state = match (true) {
            $invite->consumed_at !== null => 'accepted',
            $invite->revoked_at !== null => 'revoked',
            $invite->expires_at?->isPast() ?? false => 'expired',
            default => 'pending',
        };

        return [
            'id' => $invite->id,
            'kind' => $scope->kind,
            'scope_id' => $scope->id,
            'role' => $scope->role(),
            'name' => $invite->name,
            'email' => $invite->email,
            'school_id' => $invite->school_id,
            'foundation_id' => $invite->foundation_id,
            'target_user_id' => $invite->target_user_id,
            'status' => $state,
            'delivery' => $invite->latestDelivery ? 'email' : 'manual_pending',
            'email_delivery' => $invite->latestDelivery?->summary() ?? ['status' => 'not_sent', 'error' => null, 'attempted_at' => null, 'provider_accepted_at' => null],
            'created_at' => $invite->created_at?->toISOString(),
            'expires_at' => $invite->expires_at?->toISOString(),
            'consumed_at' => $invite->consumed_at?->toISOString(),
            'revoked_at' => $invite->revoked_at?->toISOString(),
        ];
    }
}
