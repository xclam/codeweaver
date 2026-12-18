<?php

namespace WildFoundry\CodeWeaver\Services;

/**
 * Totp — dependency-free RFC 6238 TOTP (SHA-1, 6 digits, 30s period).
 */
class Totp
{
    public const PERIOD = 30;
    public const DIGITS = 6;

    public static function generateSecret(int $bytes = 20): string
    {
        return self::base32Encode(random_bytes($bytes));
    }

    public static function code(string $base32Secret, ?int $timestamp = null, ?int $counter = null): string
    {
        $counter ??= intdiv($timestamp ?? time(), self::PERIOD);

        $key    = self::base32Decode($base32Secret);
        $binary = pack('N*', 0, $counter);
        $hash   = hash_hmac('sha1', $binary, $key, true);

        $offset = ord(substr($hash, -1)) & 0x0F;
        $value  = (ord($hash[$offset]) & 0x7F) << 24
            | (ord($hash[$offset + 1]) & 0xFF) << 16
            | (ord($hash[$offset + 2]) & 0xFF) << 8
            | (ord($hash[$offset + 3]) & 0xFF);

        return str_pad((string) ($value % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * Verify a code allowing ±$window steps of clock drift.
     */
    public static function verify(string $base32Secret, string $code, int $window = 1, ?int $timestamp = null): bool
    {
        $code = preg_replace('/\s+/', '', $code);

        if (! preg_match('/^\d{' . self::DIGITS . '}$/', $code)) {
            return false;
        }

        $current = intdiv($timestamp ?? time(), self::PERIOD);

        for ($i = -$window; $i <= $window; $i++) {
            if (hash_equals(self::code($base32Secret, counter: $current + $i), $code)) {
                return true;
            }
        }

        return false;
    }

    public static function otpauthUri(string $base32Secret, string $email, string $issuer = 'CodeWeaver Studio'): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer) . ':' . rawurlencode($email)
            . '?secret=' . $base32Secret
            . '&issuer=' . rawurlencode($issuer)
            . '&algorithm=SHA1&digits=' . self::DIGITS
            . '&period=' . self::PERIOD;
    }

    public static function base32Encode(string $bytes): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $output   = '';
        $bits     = 0;
        $buffer   = 0;

        for ($i = 0; $i < strlen($bytes); $i++) {
            $buffer = ($buffer << 8) | ord($bytes[$i]);
            $bits  += 8;

            while ($bits >= 5) {
                $bits   -= 5;
                $output .= $alphabet[($buffer >> $bits) & 0x1F];
            }
        }

        if ($bits > 0) {
            $output .= $alphabet[($buffer << (5 - $bits)) & 0x1F];
        }

        return $output;
    }

    public static function base32Decode(string $encoded): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $encoded  = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $encoded));
        $output   = '';
        $bits     = 0;
        $buffer   = 0;

        for ($i = 0; $i < strlen($encoded); $i++) {
            $buffer = ($buffer << 5) | strpos($alphabet, $encoded[$i]);
            $bits  += 5;

            if ($bits >= 8) {
                $bits   -= 8;
                $output .= chr(($buffer >> $bits) & 0xFF);
            }
        }

        return $output;
    }
}
