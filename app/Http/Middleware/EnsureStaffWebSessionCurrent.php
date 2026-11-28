<?php

namespace App\Http\Middleware;

use App\User;
use Closure;
use Illuminate\Support\Facades\Auth;

/**
 * A reset Google Authenticator stamps auth_revoked_at. Web sessions issued
 * before that stamp are signed out. API tokens are not affected.
 */
class EnsureStaffWebSessionCurrent
{
    public function handle($request, Closure $next)
    {
        $user = $request->user();

        if ($user instanceof User && $this->sessionWasRevoked($request, $user)) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect('/login')->with('status', [
                'success' => 0,
                'msg' => __('lang_v1.authenticator_session_ended'),
            ]);
        }

        return $next($request);
    }

    private function sessionWasRevoked($request, User $user): bool
    {
        if (! $user->auth_revoked_at) {
            return false;
        }

        $issuedAt = (int) $request->session()->get('staff_auth_at', 0);

        return $issuedAt < $user->auth_revoked_at->getTimestamp();
    }
}
