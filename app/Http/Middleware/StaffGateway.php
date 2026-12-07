<?php

namespace App\Http\Middleware;

use App\Staff\PortalAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class StaffGateway
{
    public function __construct(private PortalAccess $access) {}

    public function handle(Request $request, Closure $next, string $mode = 'session'): Response
    {
        $key = config('staff.bff_key');
        $origin = config('staff.origin');
        abort_unless(is_string($key) && strlen($key) >= 32 && is_string($origin) && str_starts_with($origin, 'https://'), 503);
        abort_unless(hash_equals($key, (string) $request->header('X-Staff-BFF-Key')), 401);

        $session = $this->access->authenticate($request->bearerToken());
        abort_if(($mode === 'session' || $mode === 'supervisor' || $request->headers->has('Authorization')) && ! $session, 401);
        abort_if($mode === 'supervisor' && $session->audience !== 'supervisor', 403);

        if (! $request->isMethodSafe()) {
            abort_unless(hash_equals($origin, (string) $request->header('Origin')), 419, 'Invalid origin.');
            $csrf = (string) $request->header('X-Staff-CSRF');
            $valid = $session
                ? hash_equals($session->csrf_digest, hash('sha256', $csrf))
                : $this->access->validGuestCsrf($csrf);
            abort_unless($valid, 419, 'Invalid CSRF token.');
            abort_unless($request->isJson(), 415);
            abort_if(strlen($request->getContent()) > 32768, 413);
        }

        $request->attributes->set('staff_session', $session);

        return $next($request);
    }
}
