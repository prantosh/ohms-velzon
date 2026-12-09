<?php

namespace App\Http\Middleware;

use App\Support\Sandbox;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Last in the web group, so login, maintenance, page-access and screen-lock
 * checks have all run against production first. For a test user (or an
 * Admin with "Sandbox view" on) the rest of the request -- the controller,
 * views, PDFs, after-response work -- runs on the sandbox database.
 *
 * A test user never falls back to production: if the sandbox can't be
 * used (not set up, being refreshed), they get a "sandbox unavailable"
 * page instead.
 */
class SandboxMode
{
    // logout: Laravel rewrites the user's remember_token on logout, which
    // must happen on the production row. sandbox: the Admin control page
    // (switching the view off, refreshing) always works on production.
    private const EXEMPT_PREFIXES = ['logout', 'system/sandbox'];

    public function handle(Request $request, Closure $next)
    {
        if (!Auth::check() || $this->isExempt($request) || !Sandbox::appliesTo(Auth::user())) {
            return $next($request);
        }

        $reason = Sandbox::unavailableReason();

        if ($reason !== null) {

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['status' => false, 'message' => $reason], 503);
            }

            return response()->view('sandbox-unavailable', [
                'reason' => $reason,
                'isAdmin' => Auth::user()->role === 'Admin',
            ], 503);
        }

        Sandbox::activate();

        return $next($request);
    }

    private function isExempt(Request $request): bool
    {
        $path = $request->path();

        foreach (self::EXEMPT_PREFIXES as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }
}
