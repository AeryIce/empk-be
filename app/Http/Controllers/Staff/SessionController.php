<?php

namespace App\Http\Controllers\Staff;

use App\Models\User;
use App\Staff\PortalAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Timebox;

final class SessionController
{
    public function csrf(PortalAccess $access): JsonResponse
    {
        return response()->json(['csrf' => $access->guestCsrf()]);
    }

    public function store(Request $request, PortalAccess $access): JsonResponse
    {
        $input = $request->validate(['email' => 'required|email:rfc|max:254', 'password' => 'required|string|max:1024']);
        $email = strtolower($input['email']);
        $user = (new Timebox)->call(function () use ($email, $input, $access) {
            $users = User::whereRaw('LOWER(email) = ?', [$email])->limit(2)->get();
            $candidate = $users->count() === 1 ? $users->first() : null;
            if (! $candidate) {
                Hash::make(bin2hex(random_bytes(32)));

                return null;
            }
            if (! Hash::check($input['password'], $candidate->getAuthPassword()) || ! $access->canStartSession($candidate)) {
                return null;
            }

            return $candidate;
        }, (int) config('auth.timebox_duration', 200000));
        abort_unless($user, 401, 'Invalid credentials.');

        $session = DB::transaction(function () use ($request, $user, $access) {
            $request->attributes->get('staff_session')?->update(['revoked_at' => now()]);

            return $access->issue($user);
        });

        return response()->json($session, 201);
    }

    public function destroy(Request $request): JsonResponse
    {
        $request->attributes->get('staff_session')->update(['revoked_at' => now()]);

        return response()->json(null, 204);
    }
}
