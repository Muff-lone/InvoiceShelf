<?php

declare(strict_types=1);

namespace App\Support\Mfa;

use InvalidArgumentException;

/**
 * Pure WebAuthn Level 2 registration and assertion verifier using PHP's
 * built-in OpenSSL (ES256, RS256) and libsodium (EdDSA/Ed25519) extensions.
 */
final class WebAuthnVerifier
{
    public const ALG_ES256 = -7;

    public const ALG_RS256 = -257;

    public const ALG_EDDSA = -8;

    private const FLAG_USER_PRESENT = 0x01;

    private const FLAG_USER_VERIFIED = 0x04;

    private const FLAG_ATTESTED_CREDENTIAL_DATA = 0x40;

    private const ES256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d03010703420004';

    private const RSA_OID_ALGORITHM_IDENTIFIER = '300d06092a864886f70d0101010500';

    public static function base64UrlEncode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $encoded): string
    {
        if ($encoded === '' || ! preg_match('/^[A-Za-z0-9\-_]+={0,2}$/', $encoded)) {
            throw new InvalidArgumentException('Invalid base64url string.');
        }

        $standard = strtr($encoded, '-_', '+/');
        $remainder = strlen($standard) % 4;
        if ($remainder > 0) {
            $standard .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($standard, true);
        if ($decoded === false) {
            throw new InvalidArgumentException('Failed to decode base64url string.');
        }

        return $decoded;
    }

    /**
     * @param  list<string>  $allowedOrigins
     * @return array{credential_id: string, public_key: string, algorithm: int, sign_count: int, aaguid: string|null}
     */
    public static function verifyRegistration(
        string $clientDataJsonB64,
        string $attestationObjectB64,
        string $expectedChallengeB64,
        string $expectedRpId,
        array $allowedOrigins,
    ): array {
        $clientDataRaw = self::base64UrlDecode($clientDataJsonB64);
        self::assertValidClientData($clientDataRaw, 'webauthn.create', $expectedChallengeB64, $allowedOrigins);

        $attestationBytes = self::base64UrlDecode($attestationObjectB64);
        $attestationObject = CborDecoder::decode($attestationBytes);
        if (! is_array($attestationObject) || ! isset($attestationObject['authData']) || ! is_string($attestationObject['authData'])) {
            throw new InvalidArgumentException('Attestation object is missing authenticator data.');
        }

        $authData = $attestationObject['authData'];
        if (strlen($authData) < 55) {
            throw new InvalidArgumentException('Authenticator data is too short for registration.');
        }

        $rpIdHash = substr($authData, 0, 32);
        if (! hash_equals(hash('sha256', $expectedRpId, true), $rpIdHash)) {
            throw new InvalidArgumentException('RP ID hash mismatch.');
        }

        $flags = ord($authData[32]);
        if (($flags & self::FLAG_USER_PRESENT) === 0) {
            throw new InvalidArgumentException('User presence flag was not set.');
        }
        if (($flags & self::FLAG_ATTESTED_CREDENTIAL_DATA) === 0) {
            throw new InvalidArgumentException('Attested credential data flag was not set.');
        }

        $signCount = unpack('N', substr($authData, 33, 4))[1];
        $aaguid = self::formatUuid(substr($authData, 37, 16));
        $credentialIdLength = unpack('n', substr($authData, 53, 2))[1];

        if ($credentialIdLength < 1 || strlen($authData) < 55 + $credentialIdLength) {
            throw new InvalidArgumentException('Invalid credential ID length.');
        }

        $credentialId = substr($authData, 55, $credentialIdLength);
        $coseOffset = 55 + $credentialIdLength;
        $coseKey = CborDecoder::decode($authData, $coseOffset);

        if (! is_array($coseKey) || ! isset($coseKey[3]) || ! is_int($coseKey[3])) {
            throw new InvalidArgumentException('Invalid COSE public key.');
        }

        $algorithm = $coseKey[3];
        $storedPublicKey = self::convertCoseKey($coseKey, $algorithm);

        return [
            'credential_id' => self::base64UrlEncode($credentialId),
            'public_key' => $storedPublicKey,
            'algorithm' => $algorithm,
            'sign_count' => $signCount,
            'aaguid' => $aaguid,
        ];
    }

    /**
     * @param  list<string>  $allowedOrigins
     */
    public static function verifyAssertion(
        string $clientDataJsonB64,
        string $authenticatorDataB64,
        string $signatureB64,
        string $expectedChallengeB64,
        string $expectedRpId,
        array $allowedOrigins,
        string $storedPublicKey,
        int $algorithm,
        int $storedSignCount,
        bool $requireUserVerification = false,
    ): int {
        $clientDataRaw = self::base64UrlDecode($clientDataJsonB64);
        self::assertValidClientData($clientDataRaw, 'webauthn.get', $expectedChallengeB64, $allowedOrigins);

        $authData = self::base64UrlDecode($authenticatorDataB64);
        if (strlen($authData) < 37) {
            throw new InvalidArgumentException('Authenticator data is too short.');
        }

        $rpIdHash = substr($authData, 0, 32);
        if (! hash_equals(hash('sha256', $expectedRpId, true), $rpIdHash)) {
            throw new InvalidArgumentException('RP ID hash mismatch.');
        }

        $flags = ord($authData[32]);
        if (($flags & self::FLAG_USER_PRESENT) === 0) {
            throw new InvalidArgumentException('User presence flag was not set.');
        }
        if ($requireUserVerification && ($flags & self::FLAG_USER_VERIFIED) === 0) {
            throw new InvalidArgumentException('User verification is required for passwordless passkey login.');
        }

        $signature = self::base64UrlDecode($signatureB64);
        $signedData = $authData.hash('sha256', $clientDataRaw, true);

        $valid = match ($algorithm) {
            self::ALG_ES256, self::ALG_RS256 => self::verifyOpenSslSignature($signedData, $signature, $storedPublicKey),
            self::ALG_EDDSA => self::verifyEd25519Signature($signedData, $signature, $storedPublicKey),
            default => throw new InvalidArgumentException("Unsupported WebAuthn algorithm: {$algorithm}."),
        };

        if (! $valid) {
            throw new InvalidArgumentException('Passkey signature verification failed.');
        }

        $newSignCount = unpack('N', substr($authData, 33, 4))[1];
        if (($storedSignCount > 0 || $newSignCount > 0) && $newSignCount <= $storedSignCount) {
            throw new InvalidArgumentException('Passkey signature counter did not advance.');
        }

        return $newSignCount;
    }

    /**
     * @param  list<string>  $allowedOrigins
     */
    private static function assertValidClientData(
        string $clientDataRaw,
        string $expectedType,
        string $expectedChallengeB64,
        array $allowedOrigins,
    ): void {
        $clientData = json_decode($clientDataRaw, true);
        if (! is_array($clientData)) {
            throw new InvalidArgumentException('Invalid clientDataJSON.');
        }

        if (($clientData['type'] ?? null) !== $expectedType) {
            throw new InvalidArgumentException('Unexpected WebAuthn clientData type.');
        }

        $challenge = $clientData['challenge'] ?? null;
        if (! is_string($challenge) || ! hash_equals($expectedChallengeB64, $challenge)) {
            throw new InvalidArgumentException('WebAuthn challenge mismatch.');
        }

        $origin = $clientData['origin'] ?? null;
        if (! is_string($origin) || ! in_array($origin, $allowedOrigins, true)) {
            throw new InvalidArgumentException('WebAuthn origin is not allowed.');
        }
    }

    /**
     * @param  array<int|string, mixed>  $coseKey
     */
    private static function convertCoseKey(array $coseKey, int $algorithm): string
    {
        if ($algorithm === self::ALG_ES256) {
            $kty = $coseKey[1] ?? null;
            $crv = $coseKey[-1] ?? null;
            $x = $coseKey[-2] ?? null;
            $y = $coseKey[-3] ?? null;

            if ($kty !== 2 || $crv !== 1 || ! is_string($x) || ! is_string($y) || strlen($x) !== 32 || strlen($y) !== 32) {
                throw new InvalidArgumentException('Invalid ES256 COSE key parameters.');
            }

            $der = hex2bin(self::ES256_SPKI_PREFIX).$x.$y;
            $pem = self::derToPem($der);
            if (openssl_pkey_get_public($pem) === false) {
                throw new InvalidArgumentException('Generated ES256 PEM public key is invalid.');
            }

            return $pem;
        }

        if ($algorithm === self::ALG_RS256) {
            $kty = $coseKey[1] ?? null;
            $n = $coseKey[-1] ?? null;
            $e = $coseKey[-2] ?? null;

            if ($kty !== 3 || ! is_string($n) || ! is_string($e) || $n === '' || $e === '') {
                throw new InvalidArgumentException('Invalid RS256 COSE key parameters.');
            }

            $rsaKey = self::asn1Sequence(self::asn1Integer($n).self::asn1Integer($e));
            $bitString = self::asn1BitString($rsaKey);
            $der = self::asn1Sequence(hex2bin(self::RSA_OID_ALGORITHM_IDENTIFIER).$bitString);
            $pem = self::derToPem($der);
            if (openssl_pkey_get_public($pem) === false) {
                throw new InvalidArgumentException('Generated RS256 PEM public key is invalid.');
            }

            return $pem;
        }

        if ($algorithm === self::ALG_EDDSA) {
            $kty = $coseKey[1] ?? null;
            $crv = $coseKey[-1] ?? null;
            $x = $coseKey[-2] ?? null;

            if ($kty !== 1 || $crv !== 6 || ! is_string($x) || strlen($x) !== 32) {
                throw new InvalidArgumentException('Invalid Ed25519 COSE key parameters.');
            }

            return self::base64UrlEncode($x);
        }

        throw new InvalidArgumentException("Unsupported COSE algorithm: {$algorithm}.");
    }

    private static function verifyOpenSslSignature(string $signedData, string $signature, string $pem): bool
    {
        $publicKey = openssl_pkey_get_public($pem);
        if ($publicKey === false) {
            return false;
        }

        return openssl_verify($signedData, $signature, $publicKey, OPENSSL_ALGO_SHA256) === 1;
    }

    private static function verifyEd25519Signature(string $signedData, string $signature, string $rawKeyB64): bool
    {
        if (! function_exists('sodium_crypto_sign_verify_detached')) {
            throw new InvalidArgumentException('libsodium is required to verify Ed25519 passkeys.');
        }

        $publicKey = self::base64UrlDecode($rawKeyB64);
        if (strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }

        return sodium_crypto_sign_verify_detached($signature, $signedData, $publicKey);
    }

    private static function derToPem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    private static function asn1Length(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }

        $encoded = ltrim(pack('N', $length), "\x00");

        return chr(0x80 | strlen($encoded)).$encoded;
    }

    private static function asn1Sequence(string $content): string
    {
        return "\x30".self::asn1Length(strlen($content)).$content;
    }

    private static function asn1BitString(string $content): string
    {
        $payload = "\x00".$content;

        return "\x03".self::asn1Length(strlen($payload)).$payload;
    }

    private static function asn1Integer(string $unsignedBytes): string
    {
        $trimmed = ltrim($unsignedBytes, "\x00");
        if ($trimmed === '') {
            $trimmed = "\x00";
        }
        if ((ord($trimmed[0]) & 0x80) !== 0) {
            $trimmed = "\x00".$trimmed;
        }

        return "\x02".self::asn1Length(strlen($trimmed)).$trimmed;
    }

    private static function formatUuid(string $raw16): ?string
    {
        if (strlen($raw16) !== 16 || $raw16 === str_repeat("\x00", 16)) {
            return null;
        }

        $hex = bin2hex($raw16);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        );
    }
}
