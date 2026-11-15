<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * After HR gives someone a temporary password, they must choose their own before using the
 * app. Until then only signing in/out, "who am I", changing the password and the bell work;
 * everything else answers 403 with code "password_change_required".
 */
class EnsurePasswordChanged
{
    private const ALLOWED = ['api/auth/*', 'api/profile/password', 'api/notifications', 'api/notifications/*'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->must_change_password && ! $request->is(...self::ALLOWED)) {
            return response()->json([
                'code' => 'password_change_required',
                'message' => 'Please choose a new password before continuing. HR gave you a temporary one.',
                'errors' => (object) [],
            ], 403);
        }

        return $next($request);
    }
}
