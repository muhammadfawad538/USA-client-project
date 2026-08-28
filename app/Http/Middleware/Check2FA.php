<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class Check2FA
{
    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::check()) {
            $user = Auth::user();
            if ($user->google2fa_enabled && $user->google2fa_secret && !session('2fa_verified')) {
                if ($request->routeIs('admin.2fa.verify') || $request->is('admin/2fa*')) {
                    return $next($request);
                }

                if ($request->wantsJson()) {
                    return response()->json([
                        'success' => false,
                        'message' => '2FA verification required.',
                        'redirect' => route('admin.2fa.verify')
                    ], 403);
                }

                return redirect()->route('admin.2fa.verify');
            }
        }

        return $next($request);
    }
}