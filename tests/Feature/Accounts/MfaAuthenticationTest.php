<?php

use App\Domains\Accounts\Application\MfaService;
use App\Domains\Accounts\Models\User;
use App\Support\Mfa\Totp;
use App\Support\Mfa\WebAuthnVerifier;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

function testCborUint(int $majorType, int $value): string
{
    $prefix = $majorType << 5;
    if ($value < 24) {
        return chr($prefix | $value);
    }
    if ($value <= 0xFF) {
        return chr($prefix | 24).chr($value);
    }
    if ($value <= 0xFFFF) {
        return chr($prefix | 25).pack('n', $value);
    }

    return chr($prefix | 26).pack('N', $value);
}

function testCborEncode(mixed $value): string
{
    if (is_int($value)) {
        return $value >= 0
            ? testCborUint(0, $value)
            : testCborUint(1, -1 - $value);
    }
    if (is_string($value)) {
        return testCborUint(3, strlen($value)).$value;
    }
    if ($value instanceof stdClass && isset($value->bytes)) {
        return testCborUint(2, strlen($value->bytes)).$value->bytes;
    }
    if (is_array($value)) {
        if (array_is_list($value)) {
            $out = testCborUint(4, count($value));
            foreach ($value as $item) {
                $out .= testCborEncode($item);
            }

            return $out;
        }
        $out = testCborUint(5, count($value));
        foreach ($value as $k => $v) {
            $out .= testCborEncode($k).testCborEncode($v);
        }

        return $out;
    }

    throw new InvalidArgumentException('Unsupported CBOR type');
}

function testCborBytes(string $raw): stdClass
{
    $obj = new stdClass;
    $obj->bytes = $raw;

    return $obj;
}

function makeEs256RegistrationPayload(string $challengeB64, string $rpId, string $origin): array
{
    $keyPair = openssl_pkey_new([
        'private_key_type' => OPENSSL_KEYTYPE_EC,
        'curve_name' => 'prime256v1',
    ]);
    $details = openssl_pkey_get_details($keyPair);
    $x = str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
    $y = str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT);

    $credId = random_bytes(16);
    $credIdB64 = WebAuthnVerifier::base64UrlEncode($credId);
    $coseKey = [
        1 => 2,
        3 => WebAuthnVerifier::ALG_ES256,
        -1 => 1,
        -2 => testCborBytes($x),
        -3 => testCborBytes($y),
    ];

    $authData = hash('sha256', $rpId, true)
        .chr(0x41)
        .pack('N', 1)
        .str_repeat("\x22", 16)
        .pack('n', strlen($credId))
        .$credId
        .testCborEncode($coseKey);

    $attObj = testCborEncode([
        'fmt' => 'none',
        'attStmt' => [],
        'authData' => testCborBytes($authData),
    ]);

    $clientData = json_encode([
        'type' => 'webauthn.create',
        'challenge' => $challengeB64,
        'origin' => $origin,
    ]);

    return [
        'keyPair' => $keyPair,
        'credential' => [
            'id' => $credIdB64,
            'rawId' => $credIdB64,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => WebAuthnVerifier::base64UrlEncode($clientData),
                'attestationObject' => WebAuthnVerifier::base64UrlEncode($attObj),
                'transports' => ['internal'],
            ],
        ],
    ];
}

function makeEs256AssertionPayload(mixed $keyPair, string $credIdB64, string $challengeB64, string $rpId, string $origin, int $signCount, bool $uv = true): array
{
    $clientData = json_encode([
        'type' => 'webauthn.get',
        'challenge' => $challengeB64,
        'origin' => $origin,
    ]);
    $authData = hash('sha256', $rpId, true).chr($uv ? 0x05 : 0x01).pack('N', $signCount);
    openssl_sign($authData.hash('sha256', $clientData, true), $signature, $keyPair, OPENSSL_ALGO_SHA256);

    return [
        'id' => $credIdB64,
        'rawId' => $credIdB64,
        'type' => 'public-key',
        'response' => [
            'clientDataJSON' => WebAuthnVerifier::base64UrlEncode($clientData),
            'authenticatorData' => WebAuthnVerifier::base64UrlEncode($authData),
            'signature' => WebAuthnVerifier::base64UrlEncode($signature),
        ],
    ];
}

beforeEach(function (): void {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);

    $company = User::where('role', 'super admin')->first()->companies()->first();
    $this->companyId = $company->id;

    $this->user = User::factory()->create([
        'email' => 'owner-mfa@example.test',
        'password' => 'SecretPass123!',
    ]);
    $this->user->companies()->attach($this->companyId);
});

test('totp setup, challenge login, replay protection, recovery code and disable work end-to-end', function () {
    Sanctum::actingAs($this->user);

    // 1. Setup requires valid password
    $this->withHeader('company', (string) $this->companyId)
        ->postJson('/api/v1/auth/mfa/totp/setup', ['password' => 'wrong'])
        ->assertUnprocessable();

    $setup = $this->withHeader('company', (string) $this->companyId)
        ->postJson('/api/v1/auth/mfa/totp/setup', ['password' => 'SecretPass123!'])
        ->assertOk()
        ->json();

    expect($setup['secret'])->not->toBeEmpty()
        ->and($setup['qr_code_data_uri'])->toStartWith('data:image/png;base64,');

    // 2. Confirm with real TOTP code
    $confirmCode = Totp::codeAt($setup['secret'], time());
    $confirmed = $this->withHeader('company', (string) $this->companyId)
        ->postJson('/api/v1/auth/mfa/totp/confirm', ['code' => $confirmCode])
        ->assertOk()
        ->json();

    expect($confirmed['totp_enabled'])->toBeTrue()
        ->and($confirmed['recovery_codes'])->toHaveCount(8);

    // 3. Bearer login now returns challenge instead of token
    $challengeRes = $this->postJson('/api/v1/auth/login', [
        'username' => 'owner-mfa@example.test',
        'password' => 'SecretPass123!',
        'device_name' => 'Test Phone',
    ])->assertOk()->json();

    expect($challengeRes['two_factor_required'])->toBeTrue()
        ->and($challengeRes['methods']['totp'])->toBeTrue()
        ->and($challengeRes)->not->toHaveKey('token');

    // 4. Replaying the exact same confirmCode in the same timestep is rejected
    $this->postJson('/api/v1/auth/mfa/verify', [
        'challenge_token' => $challengeRes['challenge_token'],
        'code' => $confirmCode,
    ])->assertUnprocessable();

    // 5. Next timestep TOTP succeeds (use a recovery code here so test stays deterministic without sleeping)
    $recoveryCode = $confirmed['recovery_codes'][0];
    $tokenRes = $this->postJson('/api/v1/auth/mfa/verify', [
        'challenge_token' => $challengeRes['challenge_token'],
        'code' => $recoveryCode,
    ])->assertOk()->json();

    expect($tokenRes['type'])->toBe('Bearer')
        ->and($tokenRes['token'])->not->toBeEmpty();

    // 6. Spent recovery code cannot be reused
    $challenge2 = $this->postJson('/api/v1/auth/login', [
        'username' => 'owner-mfa@example.test',
        'password' => 'SecretPass123!',
        'device_name' => 'Test Phone 2',
    ])->assertOk()->json();

    $this->postJson('/api/v1/auth/mfa/verify', [
        'challenge_token' => $challenge2['challenge_token'],
        'code' => $recoveryCode,
    ])->assertUnprocessable();

    // 7. Regenerate recovery codes & disable TOTP
    Sanctum::actingAs($this->user->fresh());
    $regen = $this->withHeader('company', (string) $this->companyId)
        ->postJson('/api/v1/auth/mfa/recovery-codes/regenerate', ['password' => 'SecretPass123!'])
        ->assertOk()
        ->json();
    expect($regen['recovery_codes'])->toHaveCount(8);

    $this->withHeader('company', (string) $this->companyId)
        ->postJson('/api/v1/auth/mfa/totp/disable', ['password' => 'SecretPass123!'])
        ->assertOk()
        ->assertJson(['totp_enabled' => false, 'mfa_enabled' => false]);
});

test('passkey registration, 2fa challenge assertion, passwordless login and ownership isolation work', function () {
    Sanctum::actingAs($this->user);

    $options = $this->withHeader('company', (string) $this->companyId)
        ->postJson('/api/v1/auth/mfa/passkeys/options', ['password' => 'SecretPass123!'])
        ->assertOk()
        ->json();

    $rpId = $options['publicKey']['rp']['id'];
    $origin = 'http://'.$rpId;
    $reg = makeEs256RegistrationPayload($options['publicKey']['challenge'], $rpId, $origin);

    $stored = $this->withHeader('company', (string) $this->companyId)
        ->postJson('/api/v1/auth/mfa/passkeys', [
            'registration_token' => $options['registration_token'],
            'name' => 'MacBook Touch ID',
            'credential' => $reg['credential'],
        ])
        ->assertCreated()
        ->json();

    $passkeyId = $stored['passkey']['id'];
    expect($stored['passkey']['name'])->toBe('MacBook Touch ID')
        ->and($stored['passkey'])->not->toHaveKey('public_key')
        ->and($stored['recovery_codes'])->toHaveCount(8);

    // 2FA challenge with Passkey
    $challenge = $this->postJson('/api/v1/auth/login', [
        'username' => 'owner-mfa@example.test',
        'password' => 'SecretPass123!',
        'device_name' => 'MacBook',
    ])->assertOk()->json();

    expect($challenge['two_factor_required'])->toBeTrue()
        ->and($challenge['methods']['passkey'])->toBeTrue();

    $assertOpts = $this->postJson('/api/v1/auth/mfa/passkey/options', [
        'challenge_token' => $challenge['challenge_token'],
    ])->assertOk()->json();

    $assertion = makeEs256AssertionPayload(
        $reg['keyPair'],
        $reg['credential']['id'],
        $assertOpts['publicKey']['challenge'],
        $rpId,
        $origin,
        2,
        false,
    );

    $this->postJson('/api/v1/auth/mfa/verify', [
        'challenge_token' => $challenge['challenge_token'],
        'credential' => $assertion,
    ])->assertOk()->assertJsonStructure(['type', 'token']);

    // Direct passwordless Passkey login (requires UV flag)
    $pwlessOpts = $this->postJson('/api/v1/auth/mfa/passkey/options')->assertOk()->json();
    $pwlessAssertion = makeEs256AssertionPayload(
        $reg['keyPair'],
        $reg['credential']['id'],
        $pwlessOpts['publicKey']['challenge'],
        $rpId,
        $origin,
        3,
        true,
    );

    $this->postJson('/api/v1/auth/mfa/passkey/login', [
        'passkey_login_token' => $pwlessOpts['passkey_login_token'],
        'credential' => $pwlessAssertion,
        'device_name' => 'MacBook Passwordless',
    ])->assertOk()->assertJsonStructure(['type', 'token']);

    // Another user cannot delete this passkey
    $otherUser = User::factory()->create(['password' => 'OtherPass123!']);
    Sanctum::actingAs($otherUser);
    $this->withHeader('company', (string) $this->companyId)
        ->deleteJson("/api/v1/auth/mfa/passkeys/{$passkeyId}", ['password' => 'OtherPass123!'])
        ->assertNotFound();
});

test('cli break-glass emergency code and reset commands unlock account cleanly', function () {
    $mfa = app(MfaService::class);
    $setup = $mfa->beginTotpSetup($this->user);
    $mfa->confirmTotpSetup($this->user, Totp::codeAt($setup['secret'], time()));
    expect($this->user->refresh()->hasMfaEnabled())->toBeTrue();

    // Emergency code unlocks without disabling MFA
    $emergencyCode = $mfa->generateEmergencyCode($this->user, 10);
    $challenge = $this->postJson('/api/v1/auth/login', [
        'username' => 'owner-mfa@example.test',
        'password' => 'SecretPass123!',
        'device_name' => 'Rescue Device',
    ])->assertOk()->json();

    $this->postJson('/api/v1/auth/mfa/verify', [
        'challenge_token' => $challenge['challenge_token'],
        'code' => $emergencyCode,
    ])->assertOk()->assertJsonStructure(['type', 'token']);

    expect($this->user->refresh()->hasMfaEnabled())->toBeTrue();

    // Artisan CLI mfa:emergency-code command runs successfully
    Artisan::call('mfa:emergency-code', ['email' => 'owner-mfa@example.test']);
    expect(Artisan::output())->toContain('owner-mfa@example.test');

    // Artisan CLI mfa:reset disables everything
    Artisan::call('mfa:reset', ['email' => 'owner-mfa@example.test', '--force' => true]);
    expect($this->user->refresh()->hasMfaEnabled())->toBeFalse()
        ->and($this->user->two_factor_recovery_codes)->toBeNull();
});

test('mfa challenge is invalidated after 5 invalid attempts', function () {
    $mfa = app(MfaService::class);
    $setup = $mfa->beginTotpSetup($this->user);
    $codes = $mfa->confirmTotpSetup($this->user, Totp::codeAt($setup['secret'], time()));

    $challenge = $this->postJson('/api/v1/auth/login', [
        'username' => 'owner-mfa@example.test',
        'password' => 'SecretPass123!',
        'device_name' => 'Brute Force',
    ])->assertOk()->json();

    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/v1/auth/mfa/verify', [
            'challenge_token' => $challenge['challenge_token'],
            'code' => '999999',
        ])->assertUnprocessable();
    }

    // Even a valid recovery code is rejected now that the challenge was burned
    $this->postJson('/api/v1/auth/mfa/verify', [
        'challenge_token' => $challenge['challenge_token'],
        'code' => $codes[0],
    ])->assertUnprocessable();
});
