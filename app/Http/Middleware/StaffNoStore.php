<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class StaffNoStore
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api/staff', 'api/staff/*')) {
            return $next($request);
        }

        $request->headers->set('Accept', 'application/json');
        $request->headers->set('X-Request-ID', (string) Str::uuid());
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
