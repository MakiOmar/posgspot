<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class EnsureKbCaller
{
    public function handle(Request $request, Closure $next)
    {
        $configured = (string) config('services.kb.caller_secret', '');
        $provided = (string) $request->header('X-KB-Caller', '');

        if ($configured === '' || $provided === '' || ! hash_equals($configured, $provided)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        return $next($request);
    }
}
