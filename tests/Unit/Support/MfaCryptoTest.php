<?php

use App\Support\Mfa\CborDecoder;
use App\Support\Mfa\Totp;
use App\Support\Mfa\WebAuthnVerifier;

function cborEncodeUint(int $majorType, int $value): string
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

function cborEncode(mixed $value): string
{
    if (is_int($value)) {
        return $value >= 0
            ? cborEncodeUint(0, $value)
            : cborEncodeUint(1, -1 - $value);
    }
    if (is_string($value)) {
        // Use helper wrapper arrays for byte strings via stdClass in tests
        return cborEncodeUint(3, strlen($value)).$value;
    }
    if ($value instanceof stdClass && isset($value->bytes)) {
        return cborEncodeUint(2, strlen($value->bytes)).$value->bytes;
    }
    if (is_array($value)) {
        if (array_is_list($value)) {
            $out = cborEncodeUint(4, count($value));
            foreach ($value as $item) {
                $out .= cborEncode($item);
            }

            return $out;
        }
        $out = cborEncodeUint(5, count($value));
        foreach ($value as $k => $v) {
            $out .= cborEncode($k).cborEncode($v);
        }

        return $out;
    }

    throw new InvalidArgumentException('Unsupported test CBOR value.');
}

function cborBytes(string $raw): stdClass
{
    $obj = new stdClass;
    $obj->bytes = $raw;

    return $obj;
}

test('totp generates RFC 6238 test vector and prevents replay within same timestep', function () {
    // RFC 6238 Appendix B SHA-1 secret: "12345678901234567890"
    $secret = Totp::base32Encode('12345678901234567890');
    expect(Totp::codeAt($secret, 59, 8))->toBe('94287082');

    $now = 1_700_000_010;
    $code = Totp::codeAt($secret, $now);
    $step = Totp::verify($secret, $code, null, 1, $now);

    expect($step)->toBe(intdiv($now, 30))
        ->and(Totp::verify($secret, $code, $step, 1, $now))->toBeNull()
        ->and(Totp::verify($secret, '000000', null, 1, $now))->toBeNull();
});

test('cbor decoder parses maps, negative integers and rejects truncated input', function () {
    $encoded = cborEncode([
        1 => 2,
        -1 => 1,
        'fmt' => 'none',
        'raw' => cborBytes("\x01\x02\x03"),
    ]);

    expect(CborDecoder::decode($encoded))->toBe([
        1 => 2,
        -1 => 1,
        'fmt' => 'none',
        'raw' => "\x01\x02\x03",
    ]);

    expect(fn () => CborDecoder::decode("\x58\x10abc"))->toThrow(InvalidArgumentException::class);
});

test('webauthn verifier validates real ES256 registration and assertion and rejects tampering', function () {
    $keyPair = openssl_pkey_new([
        'private_key_type' => OPENSSL_KEYTYPE_EC,
        'curve_name' => 'prime256v1',
    ]);
    $details = openssl_pkey_get_details($keyPair);
    $x = str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
    $y = str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT);

    $coseKey = [
        1 => 2,
        3 => WebAuthnVerifier::ALG_ES256,
        -1 => 1,
        -2 => cborBytes($x),
        -3 => cborBytes($y),
    ];

    $rpId = 'invoice.example.test';
    $origin = 'https://invoice.example.test';
    $challenge = WebAuthnVerifier::base64UrlEncode(random_bytes(32));
    $credId = random_bytes(16);

    $authData = hash('sha256', $rpId, true)
        .chr(0x41) // UP + AT
        .pack('N', 1)
        .str_repeat("\x11", 16)
        .pack('n', strlen($credId))
        .$credId
        .cborEncode($coseKey);

    $attestationObj = cborEncode([
        'fmt' => 'none',
        'attStmt' => [],
        'authData' => cborBytes($authData),
    ]);

    $clientDataCreate = json_encode([
        'type' => 'webauthn.create',
        'challenge' => $challenge,
        'origin' => $origin,
    ]);

    $registered = WebAuthnVerifier::verifyRegistration(
        WebAuthnVerifier::base64UrlEncode($clientDataCreate),
        WebAuthnVerifier::base64UrlEncode($attestationObj),
        $challenge,
        $rpId,
        [$origin],
    );

    expect($registered['credential_id'])->toBe(WebAuthnVerifier::base64UrlEncode($credId))
        ->and($registered['algorithm'])->toBe(WebAuthnVerifier::ALG_ES256)
        ->and($registered['sign_count'])->toBe(1);

    // Valid assertion with UP + UV and incremented sign_count = 2
    $assertChallenge = WebAuthnVerifier::base64UrlEncode(random_bytes(32));
    $clientDataGet = json_encode([
        'type' => 'webauthn.get',
        'challenge' => $assertChallenge,
        'origin' => $origin,
    ]);
    $assertAuthData = hash('sha256', $rpId, true).chr(0x05).pack('N', 2); // UP + UV
    $signedData = $assertAuthData.hash('sha256', $clientDataGet, true);
    openssl_sign($signedData, $signature, $keyPair, OPENSSL_ALGO_SHA256);

    $newCount = WebAuthnVerifier::verifyAssertion(
        WebAuthnVerifier::base64UrlEncode($clientDataGet),
        WebAuthnVerifier::base64UrlEncode($assertAuthData),
        WebAuthnVerifier::base64UrlEncode($signature),
        $assertChallenge,
        $rpId,
        [$origin],
        $registered['public_key'],
        $registered['algorithm'],
        $registered['sign_count'],
        true,
    );

    expect($newCount)->toBe(2);

    // Reject wrong origin
    expect(fn () => WebAuthnVerifier::verifyAssertion(
        WebAuthnVerifier::base64UrlEncode($clientDataGet),
        WebAuthnVerifier::base64UrlEncode($assertAuthData),
        WebAuthnVerifier::base64UrlEncode($signature),
        $assertChallenge,
        $rpId,
        ['https://evil.example'],
        $registered['public_key'],
        $registered['algorithm'],
        $registered['sign_count'],
        true,
    ))->toThrow(InvalidArgumentException::class);

    // Reject sign-count rollback / non-increment
    expect(fn () => WebAuthnVerifier::verifyAssertion(
        WebAuthnVerifier::base64UrlEncode($clientDataGet),
        WebAuthnVerifier::base64UrlEncode($assertAuthData),
        WebAuthnVerifier::base64UrlEncode($signature),
        $assertChallenge,
        $rpId,
        [$origin],
        $registered['public_key'],
        $registered['algorithm'],
        2,
        true,
    ))->toThrow(InvalidArgumentException::class);

    // Reject missing UV flag when passwordless login requires it
    $noUvAuthData = hash('sha256', $rpId, true).chr(0x01).pack('N', 3);
    openssl_sign($noUvAuthData.hash('sha256', $clientDataGet, true), $noUvSig, $keyPair, OPENSSL_ALGO_SHA256);
    expect(fn () => WebAuthnVerifier::verifyAssertion(
        WebAuthnVerifier::base64UrlEncode($clientDataGet),
        WebAuthnVerifier::base64UrlEncode($noUvAuthData),
        WebAuthnVerifier::base64UrlEncode($noUvSig),
        $assertChallenge,
        $rpId,
        [$origin],
        $registered['public_key'],
        $registered['algorithm'],
        2,
        true,
    ))->toThrow(InvalidArgumentException::class);
});

test('webauthn verifier validates real Ed25519 passkey registration and assertion', function () {
    $kp = sodium_crypto_sign_keypair();
    $pub = sodium_crypto_sign_publickey($kp);
    $sec = sodium_crypto_sign_secretkey($kp);

    $coseKey = [
        1 => 1,
        3 => WebAuthnVerifier::ALG_EDDSA,
        -1 => 6,
        -2 => cborBytes($pub),
    ];

    $rpId = 'invoice.example.test';
    $origin = 'https://invoice.example.test';
    $challenge = WebAuthnVerifier::base64UrlEncode(random_bytes(32));
    $credId = random_bytes(16);

    $authData = hash('sha256', $rpId, true)
        .chr(0x41)
        .pack('N', 0)
        .str_repeat("\x00", 16)
        .pack('n', strlen($credId))
        .$credId
        .cborEncode($coseKey);

    $registered = WebAuthnVerifier::verifyRegistration(
        WebAuthnVerifier::base64UrlEncode(json_encode(['type' => 'webauthn.create', 'challenge' => $challenge, 'origin' => $origin])),
        WebAuthnVerifier::base64UrlEncode(cborEncode(['fmt' => 'none', 'attStmt' => [], 'authData' => cborBytes($authData)])),
        $challenge,
        $rpId,
        [$origin],
    );

    expect($registered['algorithm'])->toBe(WebAuthnVerifier::ALG_EDDSA);

    $assertChallenge = WebAuthnVerifier::base64UrlEncode(random_bytes(32));
    $clientDataGet = json_encode(['type' => 'webauthn.get', 'challenge' => $assertChallenge, 'origin' => $origin]);
    $assertAuthData = hash('sha256', $rpId, true).chr(0x05).pack('N', 0);
    $sig = sodium_crypto_sign_detached($assertAuthData.hash('sha256', $clientDataGet, true), $sec);

    $count = WebAuthnVerifier::verifyAssertion(
        WebAuthnVerifier::base64UrlEncode($clientDataGet),
        WebAuthnVerifier::base64UrlEncode($assertAuthData),
        WebAuthnVerifier::base64UrlEncode($sig),
        $assertChallenge,
        $rpId,
        [$origin],
        $registered['public_key'],
        $registered['algorithm'],
        0,
        true,
    );

    expect($count)->toBe(0);
});
