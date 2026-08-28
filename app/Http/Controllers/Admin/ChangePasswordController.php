<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class ChangePasswordController extends Controller
{
    public function index()
    {
        return view('admin.change-password');
    }

   
    public function update(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'current_password' => 'required',

            'new_password' => [
                'required',
                'confirmed',
                'min:8',
                'regex:/[a-z]/',      // lowercase
                'regex:/[A-Z]/',      // uppercase
                'regex:/[0-9]/',      // number
                'regex:/[@$!%*#?&]/', // special character
            ],
        ], [
            'current_password.required' => 'Current password is required.',

            'new_password.required' => 'New password is required.',
            'new_password.confirmed' => 'Confirm password does not match.',
            'new_password.min' => 'Password must be at least 8 characters.',

            'new_password.regex' =>
                'Password must contain at least one uppercase letter, one lowercase letter, one number and one special character.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'errors' => $validator->errors()
            ], 422);
        }

        $user = auth()->user();

        if (!Hash::check($request->current_password, $user->password)) {
            return response()->json([
                'errors' => [
                    'current_password' => [
                        'Current password is incorrect.'
                    ]
                ]
            ], 422);
        }

        $user->update([
            'password' => Hash::make($request->new_password)
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Password changed successfully.'
        ]);
    }
}