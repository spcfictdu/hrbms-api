<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;

// * REQUEST
use App\Http\Requests\Auth\{
    LoginRequest,
    RegisterRequest,
    LogoutRequest,
    GuestLoginRequest,
    ChangePasswordRequest,
};

// * REPOSITORY
use App\Repositories\Auth\{
    LoginRepository,
    RegisterRepository,
    LogoutRepository,
    GuestLoginRepository,
    ChangePasswordRepository,
    DeleteAccountRepository
};

class AuthController extends Controller
{
    protected $login, $register, $logout, $guestLogin, $changePassword, $deleteAccount;

    public function __construct(
        LoginRepository $login,
        RegisterRepository $register,
        LogoutRepository $logout,
        GuestLoginRepository $guestLogin,
        ChangePasswordRepository $changePassword,
        DeleteAccountRepository $deleteAccount
    ) {
        $this->login = $login;
        $this->register = $register;
        $this->logout = $logout;
        $this->guestLogin = $guestLogin;
        $this->changePassword = $changePassword;
        $this->deleteAccount = $deleteAccount;
    }

    protected function login(LoginRequest $request)
    {
        return $this->login->execute($request);
    }

    protected function register(RegisterRequest $request)
    {
        return $this->register->execute($request);
    }

    protected function logout(LogoutRequest $request)
    {
        return $this->logout->execute($request);
    }

    protected function guestLogin(GuestLoginRequest $request){
        return $this->guestLogin->execute($request);
    }

    protected function changePassword(User $user, ChangePasswordRequest $request)
    {
        return $this->changePassword->execute($user, $request);
    }

    protected function deleteAccount(User $user)
    {
        return $this->deleteAccount->execute($user);
    }
}
