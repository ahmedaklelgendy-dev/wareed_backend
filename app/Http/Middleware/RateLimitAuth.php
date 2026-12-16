<?php

namespace App\Http\Middleware;

use App\Support\ApiException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class RateLimitAuth
{
    public function handle(Request $request, Closure $next)
    {
        $key = 'auth-rate:' . ($request->ip() ?: 'unknown');
        if (RateLimiter::tooManyAttempts($key, 10)) {
            throw new ApiException('too many attempts, try later', 429);
        }
        RateLimiter::hit($key, 15 * 60);
        return $next($request);
    }
}
