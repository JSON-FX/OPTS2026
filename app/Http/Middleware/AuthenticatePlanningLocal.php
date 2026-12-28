<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticatePlanningLocal
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(app()->environment(['local', 'testing']) && config('planning_local.enabled'), 404);

        $token = config('planning_local.token');
        abort_unless(is_string($token) && strlen($token) >= 32, 503, 'Local Planning integration is not configured.');
        $supplied = $request->bearerToken();
        abort_unless(is_string($supplied) && hash_equals($token, $supplied), 401, 'Invalid integration credential.');

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
