<?php

namespace App\Repositories\Auth;

use App\Repositories\BaseRepository;
use Illuminate\Support\Facades\Hash;

class ChangePasswordRepository extends BaseRepository
{
    public function execute($user, $request)
    {
        if (!auth()->user()->hasRole('ADMIN')) {
            return response()->json(['message' => 'Not authorized'], 403);
        }

        $user->update([
            'password' => Hash::make($request->input('newPassword')),
        ]);

        return response()->json(['message' => 'Password changed successfully'], 200);

    }
}
