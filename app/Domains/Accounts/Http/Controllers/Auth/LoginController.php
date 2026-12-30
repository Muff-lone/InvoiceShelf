<?php

namespace App\Domains\Accounts\Http\Controllers\Auth;

use App\Domains\Accounts\Application\MfaService;
use App\Domains\Accounts\Http\Requests\MfaPasskeyLoginRequest;
use App\Domains\Accounts\Http\Requests\MfaVerifyRequest;
use App\Domains\Accounts\Models\User;
use App\Platform\Http\Controller;
use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Auth\AuthenticatesUsers as OpensSessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

/**
 * Cookie-session sign-in for the admin shell.
 *
 * Supports optional multi-factor authentication (TOTP, recovery/emergency code,
 * or WebAuthn passkey) as well as passwordless passkey sign-in.
 */
class LoginController extends Controller
{
    use OpensSessions;

    /**
     * Where a browser is sent once a session has been opened.
     *
     * Read by the trait through `redirectPath()`; only reached when the
     * caller did not ask for JSON, which the SPA always does.
     *
     * @var string
     */
    protected $redirectTo = AppServiceProvider::HOME;

    /**
     * Fence the sign-in action off from anyone already holding a session.
     *
     * Signing out is the one action exempted, for the obvious reason that it
     * is only ever useful while signed in. Note the guest guard redirects an
     * already-authenticated caller to the dashboard rather than refusing.
     */
    public function __construct()
    {
        $this->middleware('guest', ['except' => 'logout']);
    }

    /**
     * Verify password first; if the account has MFA enabled, issue a
     * short-lived challenge instead of opening the session cookie.
     */
    public function login(Request $request)
    {
        $this->validateLogin($request);

        if (method_exists($this, 'hasTooManyLoginAttempts') && $this->hasTooManyLoginAttempts($request)) {
            $this->fireLockoutEvent($request);

            return $this->sendLockoutResponse($request);
        }

        $email = strtolower((string) $request->input($this->username()));
        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();

        if ($user === null || ! Hash::check((string) $request->input('password'), $user->password)) {
            $this->incrementLoginAttempts($request);

            return $this->sendFailedLoginResponse($request);
        }

        if ($user->hasMfaEnabled()) {
            $this->clearLoginAttempts($request);

            return response()->json(
                app(MfaService::class)->createLoginChallenge($user, 'web', [
                    'remember' => $request->boolean('remember'),
                ])
            );
        }

        $this->guard()->login($user, $request->boolean('remember'));

        return $this->sendLoginResponse($request);
    }

    public function verifyMfa(MfaVerifyRequest $request, MfaService $mfa)
    {
        $result = $mfa->verifyLoginChallenge(
            (string) $request->validated('challenge_token'),
            'web',
            $request->validated('code'),
            $request->validated('credential'),
        );

        $this->guard()->login($result['user'], (bool) ($result['meta']['remember'] ?? false));

        return $this->sendLoginResponse($request);
    }

    public function passkeyOptions(Request $request, MfaService $mfa): JsonResponse
    {
        $challengeToken = $request->input('challenge_token');

        return response()->json(
            $mfa->beginPasskeyAssertion(
                $request,
                'web',
                is_string($challengeToken) && $challengeToken !== '' ? $challengeToken : null,
            )
        );
    }

    public function passkeyLogin(MfaPasskeyLoginRequest $request, MfaService $mfa)
    {
        $user = $mfa->verifyPasswordlessPasskeyLogin(
            (string) $request->validated('passkey_login_token'),
            'web',
            (array) $request->validated('credential'),
        );

        $this->guard()->login($user, (bool) $request->boolean('remember'));

        return $this->sendLoginResponse($request);
    }

    /**
     * Close the session opened by this controller.
     *
     * The trait's own version is replaced because it answers with a redirect
     * or a 204; this one returns nothing at all, which the framework renders
     * as an empty 200. Flushing the session and then rotating the CSRF token
     * is what stops the emptied session from being reused.
     */
    public function logout(Request $request): void
    {
        Auth::guard('web')->logout();

        $session = $request->session();
        $session->invalidate();
        $session->regenerateToken();
    }
}
