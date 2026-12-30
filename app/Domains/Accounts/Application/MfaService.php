<?php

namespace App\Domains\Accounts\Application;

use App\Domains\Accounts\Models\User;
use App\Domains\Accounts\Models\WebAuthnCredential;
use App\Support\Mfa\Totp;
use App\Support\Mfa\WebAuthnVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class MfaService
{
    private const RECOVERY_CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const RECOVERY_CODE_COUNT = 8;

    private const CHALLENGE_TTL_SECONDS = 300;

    private const SETUP_TTL_SECONDS = 900;

    private const MAX_CHALLENGE_ATTEMPTS = 5;

    /**
     * @return array{rp_id: string, allowed_origins: list<string>}
     */
    public function resolveRelyingParty(Request $request): array
    {
        $configuredRpId = trim((string) env('WEBAUTHN_RP_ID', ''));
        $host = $request->getHost();
        $rpId = $configuredRpId !== '' ? $configuredRpId : $host;

        $origins = [
            $request->getSchemeAndHttpHost(),
            "https://{$host}",
        ];

        $appUrl = trim((string) config('app.url', ''));
        if ($appUrl !== '') {
            $parsed = parse_url($appUrl);
            if (is_array($parsed) && ! empty($parsed['scheme']) && ! empty($parsed['host'])) {
                $port = isset($parsed['port']) ? ':'.$parsed['port'] : '';
                $origins[] = strtolower($parsed['scheme']).'://'.strtolower($parsed['host']).$port;
            }
        }

        if ($configuredRpId !== '') {
            $origins[] = "https://{$configuredRpId}";
        }

        return [
            'rp_id' => $rpId,
            'allowed_origins' => array_values(array_unique(array_filter($origins))),
        ];
    }

    /**
     * @return array{secret: string, otpauth_uri: string, qr_code_data_uri: string}
     */
    public function beginTotpSetup(User $user): array
    {
        $secret = Totp::generateSecret();
        Cache::put($this->totpSetupKey($user->id), $secret, self::SETUP_TTL_SECONDS);

        $issuer = (string) (config('app.name') ?: 'InvoiceShelf');
        $uri = Totp::provisioningUri($issuer, $user->email, $secret);

        return [
            'secret' => $secret,
            'otpauth_uri' => $uri,
            'qr_code_data_uri' => Totp::qrCodeDataUri($uri),
        ];
    }

    /**
     * @return list<string>
     */
    public function confirmTotpSetup(User $user, string $code): array
    {
        $secret = Cache::get($this->totpSetupKey($user->id));
        if (! is_string($secret) || $secret === '') {
            throw ValidationException::withMessages([
                'code' => ['mfa_challenge_expired'],
            ]);
        }

        $step = Totp::verify($secret, $code);
        if ($step === null) {
            throw ValidationException::withMessages([
                'code' => ['mfa_invalid_code'],
            ]);
        }

        $plainCodes = $this->mintRecoveryCodes();

        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => now(),
            'two_factor_last_used_timestep' => $step,
            'two_factor_recovery_codes' => $this->hashRecoveryCodes($plainCodes),
        ])->save();

        Cache::forget($this->totpSetupKey($user->id));

        return $plainCodes;
    }

    public function disableTotp(User $user): void
    {
        $updates = [
            'two_factor_secret' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_used_timestep' => null,
        ];

        if (! $user->hasPasskeys()) {
            $updates['two_factor_recovery_codes'] = null;
        }

        $user->forceFill($updates)->save();
        Cache::forget($this->totpSetupKey($user->id));
    }

    /**
     * @return list<string>
     */
    public function regenerateRecoveryCodes(User $user): array
    {
        if (! $user->hasMfaEnabled()) {
            throw ValidationException::withMessages([
                'mfa' => ['mfa_not_enabled'],
            ]);
        }

        $plainCodes = $this->mintRecoveryCodes();
        $user->forceFill([
            'two_factor_recovery_codes' => $this->hashRecoveryCodes($plainCodes),
        ])->save();

        return $plainCodes;
    }

    public function remainingRecoveryCodeCount(User $user): int
    {
        $codes = $user->two_factor_recovery_codes;

        return is_array($codes) ? count($codes) : 0;
    }

    /**
     * Verify a TOTP code, single-use recovery code, or CLI break-glass code.
     */
    public function verifyCode(User $user, string $submittedCode): bool
    {
        $normalized = $this->normalizeCode($submittedCode);
        if ($normalized === '') {
            return false;
        }

        // 1. CLI break-glass emergency code (single-use, time-limited).
        $emergencyKey = $this->emergencyKey($user->id);
        $emergencyHash = Cache::get($emergencyKey);
        if (is_string($emergencyHash) && hash_equals($emergencyHash, hash('sha256', $normalized))) {
            Cache::forget($emergencyKey);

            return true;
        }

        // 2. 6-digit TOTP authenticator code with replay protection.
        if ($user->hasTotpEnabled() && preg_match('/^\d{6}$/', $normalized)) {
            $step = Totp::verify(
                (string) $user->two_factor_secret,
                $normalized,
                $user->two_factor_last_used_timestep,
            );

            if ($step !== null) {
                $user->forceFill(['two_factor_last_used_timestep' => $step])->save();

                return true;
            }
        }

        // 3. Single-use hashed recovery code.
        $storedHashes = $user->two_factor_recovery_codes;
        if (is_array($storedHashes) && $storedHashes !== []) {
            foreach ($storedHashes as $index => $hash) {
                if (is_string($hash) && Hash::check($normalized, $hash)) {
                    unset($storedHashes[$index]);
                    $user->forceFill([
                        'two_factor_recovery_codes' => array_values($storedHashes),
                    ])->save();

                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array{registration_token: string, publicKey: array<string, mixed>}
     */
    public function beginPasskeyRegistration(User $user, Request $request): array
    {
        $rp = $this->resolveRelyingParty($request);
        $challengeB64 = WebAuthnVerifier::base64UrlEncode(random_bytes(32));
        $registrationToken = Str::random(64);

        Cache::put(
            $this->webAuthnRegKey($registrationToken),
            [
                'user_id' => $user->id,
                'challenge' => $challengeB64,
                'rp_id' => $rp['rp_id'],
                'allowed_origins' => $rp['allowed_origins'],
            ],
            self::CHALLENGE_TTL_SECONDS,
        );

        $excludeCredentials = $user->webauthnCredentials()
            ->get(['credential_id', 'transports'])
            ->map(function (WebAuthnCredential $cred): array {
                $entry = [
                    'type' => 'public-key',
                    'id' => $cred->credential_id,
                ];
                if (is_array($cred->transports) && $cred->transports !== []) {
                    $entry['transports'] = array_values($cred->transports);
                }

                return $entry;
            })
            ->values()
            ->all();

        return [
            'registration_token' => $registrationToken,
            'publicKey' => [
                'rp' => [
                    'name' => (string) (config('app.name') ?: 'InvoiceShelf'),
                    'id' => $rp['rp_id'],
                ],
                'user' => [
                    'id' => WebAuthnVerifier::base64UrlEncode((string) $user->id),
                    'name' => $user->email,
                    'displayName' => $user->name ?: $user->email,
                ],
                'challenge' => $challengeB64,
                'pubKeyCredParams' => [
                    ['type' => 'public-key', 'alg' => WebAuthnVerifier::ALG_ES256],
                    ['type' => 'public-key', 'alg' => WebAuthnVerifier::ALG_RS256],
                    ['type' => 'public-key', 'alg' => WebAuthnVerifier::ALG_EDDSA],
                ],
                'timeout' => 60000,
                'attestation' => 'none',
                'excludeCredentials' => $excludeCredentials,
                'authenticatorSelection' => [
                    'residentKey' => 'preferred',
                    'userVerification' => 'preferred',
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $credentialPayload
     * @return array{passkey: WebAuthnCredential, recovery_codes: list<string>|null}
     */
    public function completePasskeyRegistration(
        User $user,
        string $registrationToken,
        string $name,
        array $credentialPayload,
    ): array {
        $pending = Cache::pull($this->webAuthnRegKey($registrationToken));
        if (! is_array($pending) || (int) ($pending['user_id'] ?? 0) !== (int) $user->id) {
            throw ValidationException::withMessages([
                'credential' => ['mfa_challenge_expired'],
            ]);
        }

        $response = $credentialPayload['response'] ?? [];
        $clientDataJson = (string) ($response['clientDataJSON'] ?? '');
        $attestationObject = (string) ($response['attestationObject'] ?? '');
        $transports = isset($response['transports']) && is_array($response['transports'])
            ? array_values(array_filter($response['transports'], 'is_string'))
            : null;

        try {
            $verified = WebAuthnVerifier::verifyRegistration(
                $clientDataJson,
                $attestationObject,
                (string) $pending['challenge'],
                (string) $pending['rp_id'],
                $pending['allowed_origins'],
            );
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'credential' => ['webauthn_verification_failed'],
            ]);
        }

        if (WebAuthnCredential::query()->where('credential_id', $verified['credential_id'])->exists()) {
            throw ValidationException::withMessages([
                'credential' => ['webauthn_verification_failed'],
            ]);
        }

        $passkey = $user->webauthnCredentials()->create([
            'name' => trim($name),
            'credential_id' => $verified['credential_id'],
            'public_key' => $verified['public_key'],
            'algorithm' => $verified['algorithm'],
            'sign_count' => $verified['sign_count'],
            'aaguid' => $verified['aaguid'],
            'transports' => $transports,
        ]);

        $plainCodes = null;
        if (empty($user->two_factor_recovery_codes)) {
            $plainCodes = $this->mintRecoveryCodes();
            $user->forceFill([
                'two_factor_recovery_codes' => $this->hashRecoveryCodes($plainCodes),
            ])->save();
        }

        return [
            'passkey' => $passkey,
            'recovery_codes' => $plainCodes,
        ];
    }

    public function deletePasskey(User $user, int $credentialId): void
    {
        $credential = $user->webauthnCredentials()->whereKey($credentialId)->first();
        if ($credential === null) {
            abort(404);
        }

        $credential->delete();

        if (! $user->refresh()->hasMfaEnabled()) {
            $user->forceFill(['two_factor_recovery_codes' => null])->save();
        }
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array{two_factor_required: true, challenge_token: string, methods: array{totp: bool, recovery_code: bool, passkey: bool}}
     */
    public function createLoginChallenge(User $user, string $transport, array $meta = []): array
    {
        $token = Str::random(64);
        Cache::put(
            $this->loginChallengeKey($token),
            [
                'user_id' => $user->id,
                'transport' => $transport,
                'meta' => $meta,
                'attempts' => 0,
            ],
            self::CHALLENGE_TTL_SECONDS,
        );

        return [
            'two_factor_required' => true,
            'challenge_token' => $token,
            'methods' => [
                'totp' => $user->hasTotpEnabled(),
                'recovery_code' => $this->remainingRecoveryCodeCount($user) > 0,
                'passkey' => $user->hasPasskeys(),
            ],
        ];
    }

    /**
     * @return array{passkey_login_token?: string, publicKey: array<string, mixed>}
     */
    public function beginPasskeyAssertion(Request $request, string $transport, ?string $challengeToken = null): array
    {
        $rp = $this->resolveRelyingParty($request);
        $challengeB64 = WebAuthnVerifier::base64UrlEncode(random_bytes(32));

        if ($challengeToken !== null && $challengeToken !== '') {
            $challenge = Cache::get($this->loginChallengeKey($challengeToken));
            if (! is_array($challenge) || ($challenge['transport'] ?? null) !== $transport) {
                throw ValidationException::withMessages([
                    'challenge_token' => ['mfa_challenge_expired'],
                ]);
            }

            $user = User::find($challenge['user_id'] ?? null);
            if ($user === null) {
                throw ValidationException::withMessages([
                    'challenge_token' => ['mfa_challenge_expired'],
                ]);
            }

            $allowCredentials = $user->webauthnCredentials()
                ->get(['credential_id', 'transports'])
                ->map(function (WebAuthnCredential $cred): array {
                    $entry = [
                        'type' => 'public-key',
                        'id' => $cred->credential_id,
                    ];
                    if (is_array($cred->transports) && $cred->transports !== []) {
                        $entry['transports'] = array_values($cred->transports);
                    }

                    return $entry;
                })
                ->values()
                ->all();

            Cache::put(
                $this->webAuthnAssertKey($challengeToken),
                [
                    'user_id' => $user->id,
                    'transport' => $transport,
                    'challenge' => $challengeB64,
                    'rp_id' => $rp['rp_id'],
                    'allowed_origins' => $rp['allowed_origins'],
                ],
                self::CHALLENGE_TTL_SECONDS,
            );

            return [
                'publicKey' => [
                    'challenge' => $challengeB64,
                    'rpId' => $rp['rp_id'],
                    'timeout' => 60000,
                    'allowCredentials' => $allowCredentials,
                    'userVerification' => 'preferred',
                ],
            ];
        }

        $passkeyLoginToken = Str::random(64);
        Cache::put(
            $this->webAuthnPwlessKey($passkeyLoginToken),
            [
                'transport' => $transport,
                'challenge' => $challengeB64,
                'rp_id' => $rp['rp_id'],
                'allowed_origins' => $rp['allowed_origins'],
            ],
            self::CHALLENGE_TTL_SECONDS,
        );

        return [
            'passkey_login_token' => $passkeyLoginToken,
            'publicKey' => [
                'challenge' => $challengeB64,
                'rpId' => $rp['rp_id'],
                'timeout' => 60000,
                'allowCredentials' => [],
                'userVerification' => 'required',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $credentialPayload
     * @return array{user: User, meta: array<string, mixed>}
     */
    public function verifyLoginChallenge(
        string $challengeToken,
        string $transport,
        ?string $code = null,
        ?array $credentialPayload = null,
    ): array {
        $key = $this->loginChallengeKey($challengeToken);
        $challenge = Cache::get($key);

        if (! is_array($challenge) || ($challenge['transport'] ?? null) !== $transport) {
            throw ValidationException::withMessages([
                'code' => ['mfa_challenge_expired'],
            ]);
        }

        $attempts = (int) ($challenge['attempts'] ?? 0) + 1;
        if ($attempts > self::MAX_CHALLENGE_ATTEMPTS) {
            Cache::forget($key);
            Cache::forget($this->webAuthnAssertKey($challengeToken));
            throw ValidationException::withMessages([
                'code' => ['mfa_too_many_attempts'],
            ]);
        }

        $challenge['attempts'] = $attempts;
        Cache::put($key, $challenge, self::CHALLENGE_TTL_SECONDS);

        $user = User::find($challenge['user_id'] ?? null);
        if ($user === null) {
            Cache::forget($key);
            throw ValidationException::withMessages([
                'code' => ['mfa_challenge_expired'],
            ]);
        }

        if ($credentialPayload !== null) {
            $assertState = Cache::pull($this->webAuthnAssertKey($challengeToken));
            if (! is_array($assertState) || (int) ($assertState['user_id'] ?? 0) !== (int) $user->id) {
                throw ValidationException::withMessages([
                    'credential' => ['mfa_challenge_expired'],
                ]);
            }

            $credentialId = (string) ($credentialPayload['id'] ?? $credentialPayload['rawId'] ?? '');
            $credential = $user->webauthnCredentials()->where('credential_id', $credentialId)->first();
            if ($credential === null) {
                throw ValidationException::withMessages([
                    'credential' => ['webauthn_credential_not_found'],
                ]);
            }

            $this->assertPasskey($credential, $credentialPayload, $assertState, false);
        } else {
            if (! $this->verifyCode($user, (string) $code)) {
                if ($attempts >= self::MAX_CHALLENGE_ATTEMPTS) {
                    Cache::forget($key);
                    Cache::forget($this->webAuthnAssertKey($challengeToken));
                    throw ValidationException::withMessages([
                        'code' => ['mfa_too_many_attempts'],
                    ]);
                }

                throw ValidationException::withMessages([
                    'code' => ['mfa_invalid_code'],
                ]);
            }
        }

        Cache::forget($key);
        Cache::forget($this->webAuthnAssertKey($challengeToken));

        return [
            'user' => $user,
            'meta' => is_array($challenge['meta'] ?? null) ? $challenge['meta'] : [],
        ];
    }

    /**
     * @param  array<string, mixed>  $credentialPayload
     */
    public function verifyPasswordlessPasskeyLogin(
        string $passkeyLoginToken,
        string $transport,
        array $credentialPayload,
    ): User {
        $assertState = Cache::pull($this->webAuthnPwlessKey($passkeyLoginToken));
        if (! is_array($assertState) || ($assertState['transport'] ?? null) !== $transport) {
            throw ValidationException::withMessages([
                'credential' => ['mfa_challenge_expired'],
            ]);
        }

        $credentialId = (string) ($credentialPayload['id'] ?? $credentialPayload['rawId'] ?? '');
        $credential = WebAuthnCredential::query()->with('user')->where('credential_id', $credentialId)->first();
        if ($credential === null || $credential->user === null) {
            throw ValidationException::withMessages([
                'credential' => ['webauthn_credential_not_found'],
            ]);
        }

        $this->assertPasskey($credential, $credentialPayload, $assertState, true);

        return $credential->user;
    }

    public function generateEmergencyCode(User $user, int $ttlMinutes = 15): string
    {
        $raw = $this->randomAlphabetString(12);
        $formatted = substr($raw, 0, 4).'-'.substr($raw, 4, 4).'-'.substr($raw, 8, 4);

        Cache::put(
            $this->emergencyKey($user->id),
            hash('sha256', $raw),
            max(1, $ttlMinutes) * 60,
        );

        return $formatted;
    }

    public function resetAllMfa(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_last_used_timestep' => null,
        ])->save();

        $user->webauthnCredentials()->delete();
        Cache::forget($this->totpSetupKey($user->id));
        Cache::forget($this->emergencyKey($user->id));
    }

    /**
     * @param  array<string, mixed>  $credentialPayload
     * @param  array<string, mixed>  $assertState
     */
    private function assertPasskey(
        WebAuthnCredential $credential,
        array $credentialPayload,
        array $assertState,
        bool $requireUserVerification,
    ): void {
        $response = $credentialPayload['response'] ?? [];

        try {
            $newSignCount = WebAuthnVerifier::verifyAssertion(
                (string) ($response['clientDataJSON'] ?? ''),
                (string) ($response['authenticatorData'] ?? ''),
                (string) ($response['signature'] ?? ''),
                (string) $assertState['challenge'],
                (string) $assertState['rp_id'],
                $assertState['allowed_origins'],
                (string) $credential->public_key,
                (int) $credential->algorithm,
                (int) $credential->sign_count,
                $requireUserVerification,
            );
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'credential' => ['webauthn_verification_failed'],
            ]);
        }

        $credential->forceFill([
            'sign_count' => $newSignCount,
            'last_used_at' => now(),
        ])->save();
    }

    /**
     * @return list<string>
     */
    private function mintRecoveryCodes(): array
    {
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
            $raw = $this->randomAlphabetString(8);
            $codes[] = substr($raw, 0, 4).'-'.substr($raw, 4, 4);
        }

        return $codes;
    }

    /**
     * @param  list<string>  $plainCodes
     * @return list<string>
     */
    private function hashRecoveryCodes(array $plainCodes): array
    {
        return array_map(
            fn (string $code): string => Hash::make($this->normalizeCode($code)),
            $plainCodes,
        );
    }

    private function normalizeCode(string $code): string
    {
        return strtoupper(preg_replace('/[\s-]+/', '', trim($code)) ?? '');
    }

    private function randomAlphabetString(int $length): string
    {
        $alphabetLength = strlen(self::RECOVERY_CODE_ALPHABET);
        $output = '';

        for ($i = 0; $i < $length; $i++) {
            $output .= self::RECOVERY_CODE_ALPHABET[random_int(0, $alphabetLength - 1)];
        }

        return $output;
    }

    private function totpSetupKey(int $userId): string
    {
        return "mfa:totp_setup:{$userId}";
    }

    private function emergencyKey(int $userId): string
    {
        return "mfa:emergency:{$userId}";
    }

    private function loginChallengeKey(string $token): string
    {
        return 'mfa:challenge:'.hash('sha256', $token);
    }

    private function webAuthnRegKey(string $token): string
    {
        return 'mfa:webauthn:reg:'.hash('sha256', $token);
    }

    private function webAuthnAssertKey(string $token): string
    {
        return 'mfa:webauthn:assert:'.hash('sha256', $token);
    }

    private function webAuthnPwlessKey(string $token): string
    {
        return 'mfa:webauthn:pwless:'.hash('sha256', $token);
    }
}
