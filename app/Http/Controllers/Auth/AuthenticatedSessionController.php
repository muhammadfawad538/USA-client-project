<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Illuminate\Http\JsonResponse;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): View
    {
        return view('auth.login');
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse|JsonResponse
    {
        try {
            $request->authenticate();
            $request->session()->regenerate();

            $user = Auth::user();

            if ($user && $user->google2fa_enabled && $user->google2fa_secret) {
                session(['2fa_verified' => false]);
                
                $nextRoute = route('admin.2fa.verify'); 
            } else {
                session(['2fa_verified' => true]);
                
                $nextRoute = route('admin.dashboard', absolute: false);
            }

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'redirect' => $nextRoute
                ]);
            }

            return redirect()->intended($nextRoute);

        } catch (\Illuminate\Validation\ValidationException $e) {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage() 
                ], 422);
            }

            throw $e;
        }
    }

   public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('admin.login');
    }
}