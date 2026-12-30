<?php

namespace App\Domains\Accounts\Http\Controllers\Auth;

use App\Domains\Accounts\Application\MfaService;
use App\Domains\Accounts\Http\Requests\MfaConfirmTotpRequest;
use App\Domains\Accounts\Http\Requests\MfaPasswordConfirmRequest;
use App\Domains\Accounts\Http\Requests\MfaRegisterPasskeyRequest;
use App\Domains\Accounts\Http\Resources\WebAuthnCredentialResource;
use App\Platform\Http\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Authenticated MFA management endpoints for the signed-in staff user.
 */
class MfaController extends Controller
{
    public function __construct(private readonly MfaService $mfa) {}

    public function status(Request $request): JsonResponse
    {
        $user = $request->user();
        $passkeys = $user->webauthnCredentials()->orderByDesc('created_at')->get();

        return response()->json([
            'mfa_enabled' => $user->hasTotpEnabled() || $passkeys->isNotEmpty(),
            'totp_enabled' => $user->hasTotpEnabled(),
            'totp_confirmed_at' => $user->two_factor_confirmed_at?->toIso8601String(),
            'recovery_codes_remaining' => $this->mfa->remainingRecoveryCodeCount($user),
            'passkeys' => WebAuthnCredentialResource::collection($passkeys),
        ]);
    }

    public function setupTotp(MfaPasswordConfirmRequest $request): JsonResponse
    {
        $user = $request->user();
        $this->ensureCurrentPassword($user->password, (string) $request->validated('password'));

        return response()->json($this->mfa->beginTotpSetup($user));
    }

    public function confirmTotp(MfaConfirmTotpRequest $request): JsonResponse
    {
        $recoveryCodes = $this->mfa->confirmTotpSetup(
            $request->user(),
            (string) $request->validated('code'),
        );

        return response()->json([
            'totp_enabled' => true,
            'recovery_codes' => $recoveryCodes,
        ]);
    }

    public function disableTotp(MfaPasswordConfirmRequest $request): JsonResponse
    {
        $user = $request->user();
        $this->ensureCurrentPassword($user->password, (string) $request->validated('password'));

        $this->mfa->disableTotp($user);

        return response()->json([
            'totp_enabled' => false,
            'mfa_enabled' => $user->refresh()->hasMfaEnabled(),
        ]);
    }

    public function regenerateRecoveryCodes(MfaPasswordConfirmRequest $request): JsonResponse
    {
        $user = $request->user();
        $this->ensureCurrentPassword($user->password, (string) $request->validated('password'));

        return response()->json([
            'recovery_codes' => $this->mfa->regenerateRecoveryCodes($user),
        ]);
    }

    public function passkeyOptions(MfaPasswordConfirmRequest $request): JsonResponse
    {
        $user = $request->user();
        $this->ensureCurrentPassword($user->password, (string) $request->validated('password'));

        return response()->json($this->mfa->beginPasskeyRegistration($user, $request));
    }

    public function storePasskey(MfaRegisterPasskeyRequest $request): JsonResponse
    {
        $result = $this->mfa->completePasskeyRegistration(
            $request->user(),
            (string) $request->validated('registration_token'),
            (string) $request->validated('name'),
            (array) $request->validated('credential'),
        );

        return response()->json([
            'passkey' => new WebAuthnCredentialResource($result['passkey']),
            'recovery_codes' => $result['recovery_codes'],
        ], 201);
    }

    public function destroyPasskey(MfaPasswordConfirmRequest $request, int $id): JsonResponse
    {
        $user = $request->user();
        $this->ensureCurrentPassword($user->password, (string) $request->validated('password'));

        $this->mfa->deletePasskey($user, $id);

        return response()->json(['success' => true]);
    }

    private function ensureCurrentPassword(string $hashedPassword, string $submittedPassword): void
    {
        if (! Hash::check($submittedPassword, $hashedPassword)) {
            throw ValidationException::withMessages([
                'password' => ['invalid_current_password'],
            ]);
        }
    }
}
