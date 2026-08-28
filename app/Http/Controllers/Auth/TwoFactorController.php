<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use PragmaRX\Google2FA\Google2FA as Google2FAEngine;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;
use Illuminate\Http\RedirectResponse;

class TwoFactorController extends Controller
{
    public function showVerifyForm(): View|RedirectResponse
    {
        $user = Auth::user();
        if (!$user || !$user->google2fa_enabled || !$user->google2fa_secret) {
            return redirect()->route('admin.dashboard');
        }
        
        return view('auth.google2fa');
    }

    public function verify(Request $request): JsonResponse
    {
        $request->validate([
            'one_time_password' => 'required|numeric',
        ]);

        $user = Auth::user();
        
        if (!$user || !$user->google2fa_secret) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized action or 2FA not configured.'
            ], 403);
        }

        $google2fa = new Google2FAEngine();
        $secret = $user->google2fa_secret;
        $otp = $request->one_time_password;

        $valid = $google2fa->verifyKey($secret, $otp, 8);

        if ($valid) {
            session(['2fa_verified' => true]);
            session()->save(); 
            
            return response()->json([
                'success' => true,
                'redirect' => route('admin.dashboard')
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Invalid OTP code! Please check your authenticator app and try again.'
        ], 422);
    }
}