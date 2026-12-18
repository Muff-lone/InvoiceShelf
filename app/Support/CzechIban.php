<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Pure helper for Czech national bank account numbers and ISO 13616 / ISO 7064
 * MOD 97-10 IBAN calculation and validation.
 */
final class CzechIban
{
    /**
     * Strip whitespace and uppercase an IBAN string.
     */
    public static function normalize(?string $iban): ?string
    {
        if ($iban === null) {
            return null;
        }

        $cleaned = strtoupper((string) preg_replace('/\s+/', '', $iban));

        return $cleaned !== '' ? $cleaned : null;
    }

    /**
     * Format a human-readable national account string (e.g. "19-2000145399/2010").
     */
    public static function formatNational(
        ?string $accountNumber,
        ?string $bankCode,
        ?string $prefix = null,
    ): ?string {
        $number = trim((string) $accountNumber);
        if ($number === '') {
            return null;
        }

        $prefixClean = trim((string) $prefix);
        $codeClean = trim((string) $bankCode);

        $formatted = ($prefixClean !== '' && ltrim($prefixClean, '0') !== '')
            ? $prefixClean.'-'.$number
            : $number;

        if ($codeClean !== '') {
            $formatted .= '/'.$codeClean;
        }

        return $formatted;
    }

    /**
     * Deterministically compute a Czech IBAN (CZkk BBBB PPPP PPAA AAAA AAAA)
     * from national components when they conform to Czech numbering rules.
     */
    public static function fromCzechAccount(
        ?string $accountNumber,
        ?string $bankCode,
        ?string $prefix = null,
    ): ?string {
        $num = preg_replace('/\s+/', '', (string) $accountNumber);
        $code = preg_replace('/\s+/', '', (string) $bankCode);
        $pref = preg_replace('/\s+/', '', (string) $prefix);

        if ($num === '' || $code === '') {
            return null;
        }

        if (! preg_match('/^\d{1,10}$/', $num) || ! preg_match('/^\d{4}$/', $code)) {
            return null;
        }

        if ($pref !== '' && ! preg_match('/^\d{1,6}$/', $pref)) {
            return null;
        }

        $bban = $code
            .str_pad($pref, 6, '0', STR_PAD_LEFT)
            .str_pad($num, 10, '0', STR_PAD_LEFT);

        // Country "CZ" -> C=12, Z=35, followed by "00"
        $numeric = $bban.'123500';
        $remainder = self::mod97($numeric);
        $checkDigits = str_pad((string) (98 - $remainder), 2, '0', STR_PAD_LEFT);

        return 'CZ'.$checkDigits.$bban;
    }

    /**
     * Validate an IBAN checksum according to ISO 7064 MOD 97-10.
     */
    public static function isValid(?string $iban): bool
    {
        $normalized = self::normalize($iban);

        if ($normalized === null || ! preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $normalized)) {
            return false;
        }

        $rearranged = substr($normalized, 4).substr($normalized, 0, 4);
        $numeric = '';

        $length = strlen($rearranged);
        for ($i = 0; $i < $length; $i++) {
            $ch = $rearranged[$i];
            if ($ch >= 'A' && $ch <= 'Z') {
                $numeric .= (string) (ord($ch) - 55);
            } else {
                $numeric .= $ch;
            }
        }

        return self::mod97($numeric) === 1;
    }

    /**
     * Compute $numericString % 97 without arbitrary-precision overflow.
     */
    private static function mod97(string $numeric): int
    {
        $remainder = 0;
        $length = strlen($numeric);

        for ($i = 0; $i < $length; $i++) {
            $remainder = ($remainder * 10 + (int) $numeric[$i]) % 97;
        }

        return $remainder;
    }
}
