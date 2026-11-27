<?php

namespace App\Repositories\Auth;

use App\Repositories\BaseRepository;

class DeleteAccountRepository extends BaseRepository
{
    public function execute($user)
    {
        if (!auth()->user()->hasRole('ADMIN')) {
            return response()->json(['message' => 'Not authorized'], 403);
        }

        $user->delete();

        return response()->json(['message' => 'Account deleted successfully'], 200);
    }
}
