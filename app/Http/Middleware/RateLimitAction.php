<?php

namespace App\Http\Middleware;

use App\Support\ApiException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Per-user rate limit for authenticated write actions.
 * Usage: ->middleware('rate.action:bucket,maxAttempts,decayMinutes')
 * Must run after jwt.auth so the limit keys on the user, not just the IP.
 */
class RateLimitAction
{
    public function handle(Request $request, Closure $next, string $bucket, string $maxAttempts, string $decayMinutes)
    {
        $user = $request->attributes->get('auth_user');
        $who = $user ? 'user:' . (int) $user->id : 'ip:' . ($request->ip() ?: 'unknown');
        $key = 'action-rate:' . $bucket . ':' . $who;
        if (RateLimiter::tooManyAttempts($key, max(1, (int) $maxAttempts))) {
            throw new ApiException('too many attempts, try later', 429);
        }
        RateLimiter::hit($key, max(1, (int) $decayMinutes) * 60);
        return $next($request);
    }
}
