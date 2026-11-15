<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\UpdatePasswordRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * The signed-in person's own account. People can change their password and verify
 * their email here; name, email and photo are managed by HR (EmployeeController,
 * EmployeeAvatarController).
 */
class ProfileController extends Controller
{
    // POST /api/profile/verification-email — send (again) the "verify your email" link.
    public function sendVerification(Request $request): JsonResponse
    {
        if ($request->user()->hasVerifiedEmail()) {
            return response()->json(['message' => 'Your email is already verified.']);
        }

        $request->user()->sendEmailVerificationNotification();

        return response()->json(['message' => 'We sent a verification link to ' . $request->user()->email . '.']);
    }

    // PUT /api/profile/password
    public function password(UpdatePasswordRequest $request): JsonResponse
    {
        // Choosing your own password also ends a temporary one from HR.
        $request->user()->forceFill([
            'password' => Hash::make($request->validated('password')),
            'must_change_password' => false,
        ])->save();

        return response()->json(['message' => 'Password updated.']);
    }
}
