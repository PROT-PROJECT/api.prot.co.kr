<?php

namespace App\Utils;

// 인증 앱 코드 (RFC 6238: SHA1, 30초, 6자리). 앱 시계가 조금 어긋나도 되게 앞뒤 한 칸까지 받는다
final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    // 20바이트(160비트) 비밀키를 base32 32글자로
    public static function secret(): string
    {
        $secret = '';
        for ($i = 0; $i < 32; $i++) {
            $secret .= self::ALPHABET[random_int(0, 31)];
        }

        return $secret;
    }

    public static function code(string $secret, int $step): string
    {
        $bits = '';
        foreach (str_split($secret) as $char) {
            $bits .= str_pad(decbin(strpos(self::ALPHABET, $char)), 5, '0', STR_PAD_LEFT);
        }
        $key = '';
        foreach (str_split(substr($bits, 0, intdiv(strlen($bits), 8) * 8), 8) as $byte) {
            $key .= chr(bindec($byte));
        }

        $hash = hash_hmac('sha1', pack('J', $step), $key, true);
        $value = unpack('N', substr($hash, ord($hash[19]) & 15, 4))[1] & 0x7fffffff;

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }

    // 맞으면 그 코드의 시간 칸, 틀리면 null
    public static function matchedStep(string $secret, string $code): ?int
    {
        $now = intdiv(now()->getTimestamp(), 30);
        foreach ([$now - 1, $now, $now + 1] as $step) {
            if (hash_equals(self::code($secret, $step), $code)) {
                return $step;
            }
        }

        return null;
    }

    public static function uri(string $secret, string $email): string
    {
        return 'otpauth://totp/' . rawurlencode('PROT 본사') . ':' . rawurlencode($email) . '?secret=' . $secret . '&issuer=' . rawurlencode('PROT 본사');
    }
}
