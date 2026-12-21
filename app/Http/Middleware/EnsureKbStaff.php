<?php

namespace App\Http\Middleware;

use App\Services\KbStaffAuthService;
use Closure;
use Illuminate\Http\Request;

class EnsureKbStaff
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        $auth = app(KbStaffAuthService::class);

        if ($user === null || ! $auth->eligible($user) || ! $user->can('crm.escalation.create')) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        return $next($request);
    }
}
