<?php

namespace App\Http\Controllers\Staff;

use App\Models\StaffInvitation;
use App\Models\StaffInvitationDelivery;
use App\Staff\InvitationEmailDelivery;
use App\Staff\InvitationLinks;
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

    public function createLink(Request $request, InvitationLinks $links): JsonResponse
    {
        $input = $request->validate([
            'kind' => 'required|in:school,foundation',
            'id' => 'required|integer|min:1',
            'name' => 'required|string|max:120',
            'email' => 'required|email:rfc|max:254',
            'role' => 'prohibited',
            'send' => 'prohibited',
        ]);
        $scope = new Scope($input['kind'], $input['id']);
        [$invite, $url] = $links->create($request->attributes->get('staff_session')->user, $scope, $input, $this->sendKey($request));

        return response()->json($this->summary($invite) + ['activation_url' => $url], $url === null ? 200 : 201);
    }

    public function replaceLink(Request $request, string $invitation, InvitationLinks $links): JsonResponse
    {
        $input = $request->validate(['link_version' => 'required|integer|min:1']);
        [$invite, $url] = $links->replace($request->attributes->get('staff_session')->user, $invitation, (int) $input['link_version'], $this->sendKey($request));

        return response()->json($this->summary($invite) + ['activation_url' => $url]);
    }

    public function check(Request $request, Invitations $invites): JsonResponse
    {
        return response()->json($invites->check($this->token($request), $request->attributes->get('staff_session')));
    }

    public function accept(Request $request, Invitations $invites): JsonResponse
    {
        return response()->json($invites->accept($this->token($request), $request->attributes->get('staff_session'), $request->json()->all()), 201);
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

    private function token(Request $request): string
    {
        return $request->validate(['token' => 'required|string|regex:/\A[a-f0-9]{64}\z/'])['token'];
    }

    private function summary(StaffInvitation $invite): array
    {
        $scope = $invite->scope();
        $latest = $invite->latestDelivery;
        $manualLink = $latest?->status === StaffInvitationDelivery::MANUAL_LINK;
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
            'delivery' => $manualLink ? 'manual_link' : ($latest ? 'email' : 'manual_pending'),
            'link_version' => $manualLink ? $latest->id : null,
            'email_delivery' => ($manualLink ? null : $latest?->summary()) ?? ['status' => 'not_sent', 'error' => null, 'attempted_at' => null, 'provider_accepted_at' => null],
            'created_at' => $invite->created_at?->toISOString(),
            'expires_at' => $invite->expires_at?->toISOString(),
            'consumed_at' => $invite->consumed_at?->toISOString(),
            'revoked_at' => $invite->revoked_at?->toISOString(),
        ];
    }
}
