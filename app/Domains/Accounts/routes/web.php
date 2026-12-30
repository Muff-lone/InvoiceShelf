<?php

use App\Domains\Accounts\Http\Controllers\Auth\LoginController;
use App\Domains\Accounts\Http\Controllers\InvitationDeclineController;
use Illuminate\Support\Facades\Route;

Route::post('login', [LoginController::class, 'login']);
Route::post('login/mfa/verify', [LoginController::class, 'verifyMfa'])->middleware('throttle:10,1,mfa-verify');
Route::post('login/mfa/passkey/options', [LoginController::class, 'passkeyOptions'])->middleware('throttle:20,1,mfa-passkey');
Route::post('login/mfa/passkey/login', [LoginController::class, 'passkeyLogin'])->middleware('throttle:10,1,mfa-passkey-login');
Route::post('auth/logout', [LoginController::class, 'logout']);
Route::get('/invitations/{token}/decline', InvitationDeclineController::class);
