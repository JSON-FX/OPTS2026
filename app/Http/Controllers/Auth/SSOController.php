<?php

namespace App\Http\Controllers\Auth;

use App\Exceptions\SSOUnavailableException;
use App\Http\Controllers\Controller;
use App\Services\ConnectPilotHost;
use App\Services\SSOIdentityService;
use App\Services\SSOService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class SSOController extends Controller
{
    public function __construct(
        private SSOService $ssoService,
        private SSOIdentityService $identities,
    ) {}

    public function showLogin(Request $request): Response
    {
        return Inertia::render('Auth/Login', [
            'ssoError' => session('sso_error'),
        ]);
    }

    public function redirect(Request $request): RedirectResponse
    {
        $state = bin2hex(random_bytes(32));
        $request->session()->put('sso_state', $state);
        $request->session()->put('sso_state_expires_at', now()->addMinutes(10)->timestamp);

        return redirect()->away($this->ssoService->getLoginUrl($state));
    }

    public function callback(Request $request): RedirectResponse
    {
        return $this->completeCallback($request)
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    private function completeCallback(Request $request): RedirectResponse
    {
        // Validate state
        $sessionState = $request->session()->pull('sso_state');
        $stateExpiresAt = $request->session()->pull('sso_state_expires_at');
        $state = $request->query('state');
        if (! is_string($sessionState) || ! is_string($state) || ! hash_equals($sessionState, $state)
            || ! is_int($stateExpiresAt) || $stateExpiresAt <= now()->timestamp) {
            return redirect()->route('login')
                ->with('sso_error', 'Invalid authentication state. Please try again.');
        }

        $code = $request->query('code');
        try {
            $exchange = is_string($code) && $code !== '' ? $this->ssoService->exchangeCode($code) : null;
            if (! $exchange) {
                return redirect()->route('login')
                    ->with('sso_error', 'The authentication code is invalid or expired. Please try again.');
            }
            $token = $exchange['access_token'];
            $authorization = $this->ssoService->authorizeForRequest($request, $token);
            $user = $authorization ? $this->identities->synchronize($authorization) : null;
        } catch (SSOUnavailableException $exception) {
            return redirect()->route('login')
                ->with('sso_error', 'SSO is temporarily unavailable. Please try signing in again.');
        }

        if (! $user) {
            return redirect()->route('login')
                ->with('sso_error', 'Your SSO account is not eligible to access this application.');
        }

        // Update last SSO login timestamp
        $user->update(['last_sso_login_at' => now()]);

        app(ConnectPilotHost::class)->revoke($request);

        // Store JWT in session for logout
        $request->session()->put('sso_token', $token);
        $lifetime = max(60, min(28800, (int) config('session.lifetime', 120) * 60));
        $request->session()->put('sso_expires_at', now()->timestamp + min($lifetime, $exchange['expires_in'] ?? $lifetime));

        Auth::login($user);
        $request->session()->regenerate();
        $user->setCurrentSsoRole(null);

        $intended = $request->session()->pull('url.intended');
        $returnPath = route('dashboard', absolute: false);
        if (is_string($intended) && ! preg_match('/[\\\\\x00-\x20]/', $intended)) {
            $parts = parse_url($intended);
            $origin = parse_url(config('app.url'));
            if (is_array($parts) && ! isset($parts['user']) && ! isset($parts['pass'])
                && ((! isset($parts['host']) && str_starts_with($intended, '/') && ! str_starts_with($intended, '//'))
                    || (isset($parts['host']) && ($parts['scheme'] ?? null) === ($origin['scheme'] ?? null)
                        && $parts['host'] === ($origin['host'] ?? null) && ($parts['port'] ?? null) === ($origin['port'] ?? null)))) {
                $path = $parts['path'] ?? '/';
                if (str_starts_with($path, '/') && ! str_starts_with($path, '//')) {
                    $returnPath = $path.(isset($parts['query']) ? '?'.$parts['query'] : '');
                }
            }
        }

        return redirect($returnPath);
    }

    public function logout(Request $request): RedirectResponse
    {
        app(ConnectPilotHost::class)->revoke($request);

        // Best-effort SSO logout
        $ssoToken = $request->session()->get('sso_token');
        if ($ssoToken) {
            $this->ssoService->logout($ssoToken);
        }

        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
