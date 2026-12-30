<?php

declare(strict_types=1);

namespace App\Support\Mfa;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use InvalidArgumentException;

/**
 * Pure RFC 6238 TOTP implementation (HMAC-SHA1, 6 digits, 30 s step) with
 * offline QR rendering via chillerlan/php-qrcode.
 */
final class Totp
{
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public const DEFAULT_DIGITS = 6;

    public const DEFAULT_PERIOD = 30;

    public static function generateSecret(int $bytes = 20): string
    {
        return self::base32Encode(random_bytes($bytes));
    }

    public static function codeAt(
        string $secret,
        int $timestamp,
        int $digits = self::DEFAULT_DIGITS,
        int $period = self::DEFAULT_PERIOD,
    ): string {
        $counter = intdiv($timestamp, $period);

        return self::codeForTimestep($secret, $counter, $digits);
    }

    public static function codeForTimestep(
        string $secret,
        int $timestep,
        int $digits = self::DEFAULT_DIGITS,
    ): string {
        $key = self::base32Decode($secret);
        $binaryCounter = pack('N2', ($timestep >> 32) & 0xFFFFFFFF, $timestep & 0xFFFFFFFF);
        $hash = hash_hmac('sha1', $binaryCounter, $key, true);

        $offset = ord($hash[19]) & 0x0F;
        $truncated = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);

        $otp = $truncated % (10 ** $digits);

        return str_pad((string) $otp, $digits, '0', STR_PAD_LEFT);
    }

    /**
     * Verify a submitted TOTP code within ±$window timesteps and reject any
     * timestep already used (replay protection).
     *
     * Returns the matched timestep integer on success, or null on failure.
     */
    public static function verify(
        string $secret,
        string $code,
        ?int $lastUsedTimestep = null,
        int $window = 1,
        ?int $now = null,
        int $digits = self::DEFAULT_DIGITS,
        int $period = self::DEFAULT_PERIOD,
    ): ?int {
        $normalized = preg_replace('/[\s-]+/', '', $code) ?? '';
        if (! preg_match('/^\d{'.$digits.'}$/', $normalized)) {
            return null;
        }

        $currentStep = intdiv($now ?? time(), $period);
        $matchedStep = null;

        for ($delta = -$window; $delta <= $window; $delta++) {
            $step = $currentStep + $delta;
            if ($step < 0) {
                continue;
            }

            $expected = self::codeForTimestep($secret, $step, $digits);
            if (hash_equals($expected, $normalized)) {
                $matchedStep = $step;
                break;
            }
        }

        if ($matchedStep === null) {
            return null;
        }

        if ($lastUsedTimestep !== null && $matchedStep <= $lastUsedTimestep) {
            return null;
        }

        return $matchedStep;
    }

    public static function provisioningUri(
        string $issuer,
        string $accountName,
        string $secret,
        int $digits = self::DEFAULT_DIGITS,
        int $period = self::DEFAULT_PERIOD,
    ): string {
        $label = rawurlencode($issuer).':'.rawurlencode($accountName);
        $query = http_build_query([
            'secret' => strtoupper(rtrim($secret, '=')),
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => $digits,
            'period' => $period,
        ], '', '&', PHP_QUERY_RFC3986);

        return "otpauth://totp/{$label}?{$query}";
    }

    public static function qrCodeDataUri(string $otpauthUri): string
    {
        $options = new QROptions([
            'outputType' => QROutputInterface::GDIMAGE_PNG,
            'eccLevel' => EccLevel::M,
            'scale' => 6,
            'outputBase64' => true,
            'addQuietzone' => true,
        ]);

        return (new QRCode($options))->render($otpauthUri);
    }

    public static function base32Encode(string $binary): string
    {
        if ($binary === '') {
            return '';
        }

        $buffer = 0;
        $bitsLeft = 0;
        $output = '';

        $length = strlen($binary);
        for ($i = 0; $i < $length; $i++) {
            $buffer = ($buffer << 8) | ord($binary[$i]);
            $bitsLeft += 8;

            while ($bitsLeft >= 5) {
                $bitsLeft -= 5;
                $output .= self::BASE32_ALPHABET[($buffer >> $bitsLeft) & 0x1F];
            }
        }

        if ($bitsLeft > 0) {
            $output .= self::BASE32_ALPHABET[($buffer << (5 - $bitsLeft)) & 0x1F];
        }

        return $output;
    }

    public static function base32Decode(string $base32): string
    {
        $clean = strtoupper(preg_replace('/[\s=-]+/', '', $base32) ?? '');
        if ($clean === '') {
            return '';
        }

        $buffer = 0;
        $bitsLeft = 0;
        $output = '';

        $length = strlen($clean);
        for ($i = 0; $i < $length; $i++) {
            $pos = strpos(self::BASE32_ALPHABET, $clean[$i]);
            if ($pos === false) {
                throw new InvalidArgumentException('Invalid Base32 character in TOTP secret.');
            }

            $buffer = ($buffer << 5) | $pos;
            $bitsLeft += 5;

            if ($bitsLeft >= 8) {
                $bitsLeft -= 8;
                $output .= chr(($buffer >> $bitsLeft) & 0xFF);
            }
        }

        return $output;
    }
}
