<?php

namespace App\Http\Middleware;

use App\Exceptions\SSOUnavailableException;
use App\Services\ConnectPilotHost;
use App\Services\SSOIdentityService;
use App\Services\SSOOfficeService;
use App\Services\SSOService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class EnsureSsoEligibility
{
    public function __construct(private SSOService $sso, private SSOIdentityService $identities, private SSOOfficeService $offices) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $user?->setCurrentSsoRole(null);
        if (! $user || $request->routeIs('logout')) {
            return $next($request);
        }

        $token = $request->session()->get('sso_token');
        $expiresAt = $request->session()->get('sso_expires_at');
        try {
            $authorization = is_string($token) && $token !== '' && is_int($expiresAt) && $expiresAt > now()->timestamp
                ? $this->sso->authorizeForRequest($request, $token) : null;
            $identity = null;
            if (($authorization['authorized'] ?? false) === true) {
                if ($this->requiresFreshOfficeSnapshot($request)) {
                    $this->offices->sync();
                } else {
                    $this->offices->refreshIfStale();
                }
                $identity = $this->identities->synchronize($authorization, $user, refreshOffice: false);
            }
        } catch (SSOUnavailableException $exception) {
            $retryAfter = max(1, min(300, $exception->retryAfter ?? 2));
            $uri = $request->getRequestUri();
            $retryUrl = $request->isMethodSafe() && str_starts_with($uri, '/') && ! str_starts_with($uri, '//')
                && ! preg_match('/[\\\\\x00-\x20]/', $uri) ? $uri : '/dashboard';
            $response = $request->expectsJson() && ! $request->header('X-Inertia')
                ? response()->json(['message' => 'SSO is temporarily unavailable. Please retry.'], 503)
                : Inertia::render('Errors/SsoUnavailable', [
                    'retryAfter' => $retryAfter,
                    'retryUrl' => $retryUrl,
                    'auth' => ['user' => null],
                ])->toResponse($request)->setStatusCode(503);
            $response->headers->set('Retry-After', (string) $retryAfter);
            $response->headers->set('Cache-Control', 'no-store');

            return $response;
        }

        if (! $identity) {
            app(ConnectPilotHost::class)->revoke($request);
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->with('sso_error', 'Your SSO session or application access is no longer valid. Please sign in again.');
        }

        try {
            if (! $identity->canProcessTransactions()
                && $this->isBusinessMutation($request)) {
                abort(403, 'A processing SSO role and an active SSO office assignment are required to manage procurement records.');
            }

            return $next($request);
        } finally {
            $identity->setCurrentSsoRole(null);
        }
    }

    private function requiresFreshOfficeSnapshot(Request $request): bool
    {
        return ! $request->isMethodSafe()
            && ($this->isBusinessMutation($request) || $request->routeIs('admin.workflows.store', 'admin.workflows.update'));
    }

    private function isBusinessMutation(Request $request): bool
    {
        return $request->routeIs('procurements.*', 'purchase-requests.*', 'purchase-orders.*', 'vouchers.*', 'transactions.*')
            && (! $request->isMethodSafe() || $request->routeIs('*.create', '*.edit'));
    }
}
