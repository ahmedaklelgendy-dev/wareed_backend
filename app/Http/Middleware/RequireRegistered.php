<?php

namespace App\Http\Middleware;

use App\Support\ApiException;
use Closure;
use Illuminate\Http\Request;

/**
 * Blocks guest accounts (POST /auth/guest) from write actions.
 * Must run after jwt.auth, which sets the auth_user attribute.
 * Guests may browse; pledging, posting, uploading, profile changes
 * and contacting support require a real registered account, so an
 * anonymous token can never be used to harvest requesters' phones.
 */
class RequireRegistered
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->attributes->get('auth_user');
        if ($user && !empty($user->is_guest)) {
            throw ApiException::forbidden('guest account: register to continue');
        }

        return $next($request);
    }
}
