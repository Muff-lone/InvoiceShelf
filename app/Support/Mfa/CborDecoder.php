<?php

declare(strict_types=1);

namespace App\Support\Mfa;

use InvalidArgumentException;

/**
 * Minimal, bounds-checked RFC 8949 CBOR decoder for WebAuthn attestation
 * objects and COSE public keys.
 */
final class CborDecoder
{
    public static function decode(string $bytes, int &$offset = 0): mixed
    {
        $length = strlen($bytes);
        if ($offset >= $length) {
            throw new InvalidArgumentException('Unexpected end of CBOR data.');
        }

        $initial = ord($bytes[$offset]);
        $offset++;

        $majorType = $initial >> 5;
        $additionalInfo = $initial & 0x1F;

        return match ($majorType) {
            0 => self::readUnsigned($bytes, $offset, $additionalInfo),
            1 => -1 - self::readUnsigned($bytes, $offset, $additionalInfo),
            2 => self::readString($bytes, $offset, $additionalInfo),
            3 => self::readString($bytes, $offset, $additionalInfo),
            4 => self::readArray($bytes, $offset, $additionalInfo),
            5 => self::readMap($bytes, $offset, $additionalInfo),
            6 => self::readTag($bytes, $offset, $additionalInfo),
            7 => self::readSimpleOrFloat($bytes, $offset, $additionalInfo),
            default => throw new InvalidArgumentException("Unsupported CBOR major type: {$majorType}."),
        };
    }

    private static function readUnsigned(string $bytes, int &$offset, int $additionalInfo): int
    {
        if ($additionalInfo < 24) {
            return $additionalInfo;
        }

        if ($additionalInfo === 24) {
            $raw = self::consume($bytes, $offset, 1);

            return ord($raw);
        }

        if ($additionalInfo === 25) {
            $raw = self::consume($bytes, $offset, 2);

            return unpack('n', $raw)[1];
        }

        if ($additionalInfo === 26) {
            $raw = self::consume($bytes, $offset, 4);

            return unpack('N', $raw)[1];
        }

        if ($additionalInfo === 27) {
            $raw = self::consume($bytes, $offset, 8);
            $parts = unpack('Nhigh/Nlow', $raw);
            if ($parts['high'] > 0x7FFFFFFF) {
                throw new InvalidArgumentException('CBOR unsigned integer exceeds signed 64-bit range.');
            }

            return ($parts['high'] << 32) | $parts['low'];
        }

        throw new InvalidArgumentException("Invalid CBOR additional info: {$additionalInfo}.");
    }

    private static function readString(string $bytes, int &$offset, int $additionalInfo): string
    {
        if ($additionalInfo === 31) {
            $buffer = '';
            while (true) {
                if ($offset >= strlen($bytes)) {
                    throw new InvalidArgumentException('Unterminated indefinite-length CBOR string.');
                }
                if (ord($bytes[$offset]) === 0xFF) {
                    $offset++;

                    return $buffer;
                }
                $chunk = self::decode($bytes, $offset);
                if (! is_string($chunk)) {
                    throw new InvalidArgumentException('Invalid chunk in indefinite-length CBOR string.');
                }
                $buffer .= $chunk;
            }
        }

        $len = self::readUnsigned($bytes, $offset, $additionalInfo);

        return self::consume($bytes, $offset, $len);
    }

    /**
     * @return list<mixed>
     */
    private static function readArray(string $bytes, int &$offset, int $additionalInfo): array
    {
        $items = [];
        if ($additionalInfo === 31) {
            while (true) {
                if ($offset >= strlen($bytes)) {
                    throw new InvalidArgumentException('Unterminated indefinite-length CBOR array.');
                }
                if (ord($bytes[$offset]) === 0xFF) {
                    $offset++;

                    return $items;
                }
                $items[] = self::decode($bytes, $offset);
            }
        }

        $count = self::readUnsigned($bytes, $offset, $additionalInfo);
        for ($i = 0; $i < $count; $i++) {
            $items[] = self::decode($bytes, $offset);
        }

        return $items;
    }

    /**
     * @return array<int|string, mixed>
     */
    private static function readMap(string $bytes, int &$offset, int $additionalInfo): array
    {
        $map = [];
        if ($additionalInfo === 31) {
            while (true) {
                if ($offset >= strlen($bytes)) {
                    throw new InvalidArgumentException('Unterminated indefinite-length CBOR map.');
                }
                if (ord($bytes[$offset]) === 0xFF) {
                    $offset++;

                    return $map;
                }
                $key = self::decode($bytes, $offset);
                if (! is_int($key) && ! is_string($key)) {
                    throw new InvalidArgumentException('CBOR map key must be integer or string.');
                }
                $map[$key] = self::decode($bytes, $offset);
            }
        }

        $count = self::readUnsigned($bytes, $offset, $additionalInfo);
        for ($i = 0; $i < $count; $i++) {
            $key = self::decode($bytes, $offset);
            if (! is_int($key) && ! is_string($key)) {
                throw new InvalidArgumentException('CBOR map key must be integer or string.');
            }
            $map[$key] = self::decode($bytes, $offset);
        }

        return $map;
    }

    private static function readTag(string $bytes, int &$offset, int $additionalInfo): mixed
    {
        self::readUnsigned($bytes, $offset, $additionalInfo);

        return self::decode($bytes, $offset);
    }

    private static function readSimpleOrFloat(string $bytes, int &$offset, int $additionalInfo): mixed
    {
        return match ($additionalInfo) {
            20 => false,
            21 => true,
            22, 23 => null,
            24 => ord(self::consume($bytes, $offset, 1)),
            25 => self::decodeFloat16(self::consume($bytes, $offset, 2)),
            26 => unpack('G', self::consume($bytes, $offset, 4))[1],
            27 => unpack('E', self::consume($bytes, $offset, 8))[1],
            default => throw new InvalidArgumentException("Unsupported CBOR simple value: {$additionalInfo}."),
        };
    }

    private static function decodeFloat16(string $raw): float
    {
        $half = unpack('n', $raw)[1];
        $sign = ($half & 0x8000) ? -1.0 : 1.0;
        $exponent = ($half >> 10) & 0x1F;
        $fraction = $half & 0x03FF;

        if ($exponent === 0) {
            return $sign * (2 ** -14) * ($fraction / 1024);
        }
        if ($exponent === 31) {
            return $fraction === 0 ? $sign * INF : NAN;
        }

        return $sign * (2 ** ($exponent - 15)) * (1 + $fraction / 1024);
    }

    private static function consume(string $bytes, int &$offset, int $length): string
    {
        if ($length < 0 || $offset + $length > strlen($bytes)) {
            throw new InvalidArgumentException('CBOR data truncated.');
        }

        $slice = substr($bytes, $offset, $length);
        $offset += $length;

        return $slice;
    }
}
