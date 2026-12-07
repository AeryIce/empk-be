<?php

namespace App\Http\Controllers\Staff;

use App\Models\StaffInvitation;
use App\Staff\Invitations;
use App\Staff\Scope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class InvitationController
{
    public function index(): JsonResponse
    {
        return response()->json(StaffInvitation::orderByDesc('created_at')->paginate(25, [
            'id', 'school_id', 'foundation_id', 'target_user_id', 'expires_at', 'consumed_at', 'revoked_at', 'created_at',
        ]));
    }

    public function store(Request $request, Invitations $invites): JsonResponse
    {
        $input = $request->validate([
            'kind' => 'required|in:school,foundation',
            'id' => 'required|integer|min:1',
            'role' => 'sometimes|in:school_admin,foundation_admin',
        ]);
        $scope = new Scope($input['kind'], $input['id']);
        abort_if(isset($input['role']) && $input['role'] !== $scope->role(), 422, 'The staff role must match the scope.');
        $invite = $invites->prepare($request->attributes->get('staff_session')->user, $scope, $request->json()->all());

        return response()->json([
            'id' => $invite->id,
            'kind' => $scope->kind,
            'scope_id' => $scope->id,
            'role' => $scope->role(),
            'delivery' => 'manual_pending',
        ], 201);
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
}
