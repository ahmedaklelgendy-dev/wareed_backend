<?php

namespace App\Http\Middleware;

use App\Services\SecurityService;
use App\Support\ApiException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RequireAdmin
{
    public function __construct(private readonly SecurityService $security) {}

    public function handle(Request $request, Closure $next)
    {
        $header = (string) $request->header('Authorization', '');
        $parts = explode(' ', $header, 2);
        if (count($parts) !== 2 || $parts[0] !== 'Bearer' || trim($parts[1]) === '') {
            throw ApiException::unauthorized('missing token');
        }

        $token = trim($parts[1]);
        $admin = $this->security->verifyAdminToken($token);
        if ($admin !== null) {
            $request->attributes->set('auth_admin', $admin);
            return $next($request);
        }

        $payload = $this->security->verifyAccessToken($token);
        $userId = (int) ($payload->sub ?? 0);
        $user = DB::table('users')->where('id', $userId)->first();
        if (!$user) {
            throw ApiException::unauthorized('unknown user');
        }
        if ((int) ($payload->ver ?? -1) !== (int) $user->token_version) {
            throw ApiException::unauthorized('session expired');
        }
        if (!$this->security->isAdminUserId((int) $user->id)) {
            throw ApiException::forbidden('admin access required');
        }

        $request->attributes->set('auth_user', $user);
        $request->attributes->set('auth_admin', ['name' => $user->name, 'userId' => (int) $user->id]);
        return $next($request);
    }
}
