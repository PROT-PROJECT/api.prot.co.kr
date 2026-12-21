<?php

namespace App\Utils;

use Carbon\Carbon;
use Illuminate\Support\Str;

class StringUtils
{
    private const JOSA_PAIRS = [
        '(은)는' => ['은', '는'],
        '(이)가' => ['이', '가'],
        '(을)를' => ['을', '를'],
        '(와)과' => ['과', '와'],
    ];

    private static $codeFactory = null;

    public static function extractNumber(?string $text)
    {
        if ($text === null || $text === '') return null;
        return preg_replace('/[^0-9]/', '', $text);
    }

    public static function formatDate(?string $datetime)
    {
        if (empty($datetime)) return null;
        return Carbon::make($datetime)->format('Y.m.d');
    }

    public static function formatDatetime(?string $datetime)
    {
        if (empty($datetime)) return null;
        return Carbon::make($datetime)->format('Y.m.d H:i');
    }

    public static function removeHyphen(?string $contact)
    {
        if ($contact === null || $contact === '') return null;
        return preg_replace('/[\s-]+/', '', $contact);
    }

    public static function addHyphen(string $contact): string
    {
        return match (true) {
            Str::startsWith($contact, '02') => Str::replaceMatches('/^(02)(\d{3,4})(\d{4})$/', '$1-$2-$3', $contact),
            Str::startsWith($contact, '1') && Str::length($contact) === 8 => Str::replaceMatches('/^(\d{4})(\d{4})$/', '$1-$2', $contact),
            default => Str::replaceMatches('/^(\d{3})(\d{3,4})(\d{4})$/', '$1-$2-$3', $contact),
        };
    }

    public static function replaceAllSpaces(?string $text)
    {
        if (empty($text)) return null;
        return preg_replace('/\s+/', '', $text);
    }

    public static function createCodesUsing(?callable $factory): void
    {
        self::$codeFactory = $factory;
    }

    public static function randomCode(int $length = Constants::CODE_LENGTH): string
    {
        if (self::$codeFactory !== null) {
            return (self::$codeFactory)();
        }

        $characters = Constants::CODE_CHARACTERS;
        $lastIndex = strlen($characters) - 1;

        return collect(range(1, $length))
            ->map(fn () => $characters[random_int(0, $lastIndex)])
            ->implode('');
    }

    public static function uniqueCode(callable $exists): string
    {
        do {
            $code = self::randomCode();
        } while ($exists($code));

        return $code;
    }

    public static function normalizeCode(string $code): string
    {
        return preg_replace('/[^A-Z0-9]/', '', Str::upper($code));
    }

    public static function maskName(string $name): string
    {
        $length = Str::length($name);

        if ($length <= 1) {
            return '○';
        }

        return Str::substr($name, 0, 1) . Str::repeat('○', $length - 1);
    }

    public static function maskNameMiddle(string $name): string
    {
        $length = Str::length($name);

        if ($length <= 1) {
            return '*';
        }

        if ($length === 2) {
            return Str::substr($name, 0, 1) . '*';
        }

        return Str::substr($name, 0, 1) . Str::repeat('*', $length - 2) . Str::substr($name, -1);
    }

    public static function maskContact(string $contact): string
    {
        $parts = explode('-', self::addHyphen($contact));

        if (count($parts) === 3) {
            return $parts[0] . '-' . Str::repeat('*', Str::length($parts[1])) . '-' . $parts[2];
        }

        $length = Str::length($contact);

        return $length <= 4 ? Str::repeat('*', $length) : Str::repeat('*', $length - 4) . Str::substr($contact, -4);
    }

    public static function resolveJosa(string $text): string
    {
        return Str::replaceMatches('/(.)((?:\s*\([^()]*\))?[\]}\'"’”]*)(\(은\)는|\(이\)가|\(을\)를|\(와\)과)/u', function (array $matches) {
            $hasFinalConsonant = self::hasFinalConsonant($matches[1]);
            if ($hasFinalConsonant === null) {
                return $matches[0];
            }
            [$josaAfterConsonant, $josaAfterVowel] = self::JOSA_PAIRS[$matches[3]];
            return $matches[1] . $matches[2] . ($hasFinalConsonant ? $josaAfterConsonant : $josaAfterVowel);
        }, $text);
    }

    private static function hasFinalConsonant(string $character): ?bool
    {
        if (Str::isMatch('/^[가-힣]$/u', $character)) {
            return (mb_ord($character) - mb_ord('가')) % 28 !== 0;
        }
        if (ctype_digit($character)) {
            return in_array($character, ['0', '1', '3', '6', '7', '8'], true);
        }
        if (Str::isMatch('/^[A-Za-z]$/', $character)) {
            return in_array(Str::upper($character), ['L', 'M', 'N', 'R'], true);
        }
        return null;
    }

    public static function parseTireSpec($value)
    {
        $patterns = [
            '/^(\d{3})\/(\d{2})[rR](\d{2})$/' => 'full',
            '/^(\d{3})[rR](\d{2})[cC]?$/' => 'short',
            '/^(\d{3})\s+(\d{2})\s+(\d{2})$/' => 'full',
            '/^(\d{3})\s+(\d{2})$/' => 'short',
            '/^(\d{3})(\d{2})(\d{2})$/' => 'full',
            '/^(\d{3})(\d{2})$/' => 'short',

            '/^(\d{1,2})\.(\d{2})[rR](\d{2})$/' => 'bias_ply',
            '/^(\d{1,2})[rR](\d{2})$/' => 'bias_ply_simple',
        ];

        foreach ($patterns as $pattern => $type) {
            if (preg_match($pattern, $value, $matches)) {
                if ($type === 'full') {
                    return [
                        'tread_width' => (int)$matches[1],
                        'ratio_aspect' => (int)$matches[2],
                        'inch' => (int)$matches[3],
                        'title' => "{$matches[1]}/{$matches[2]}R{$matches[3]}",
                        'type' => 'radial'
                    ];
                } elseif ($type === 'short') {
                    return [
                        'tread_width' => (int)$matches[1],
                        'ratio_aspect' => 0,
                        'inch' => (int)$matches[2],
                        'title' => "{$matches[1]}R{$matches[2]}",
                        'type' => 'radial'
                    ];
                } elseif ($type === 'bias_ply') {
                    $width_inches = floatval($matches[1] . '.' . $matches[2]);
                    $width_mm = round($width_inches * 25.4);
                    return [
                        'tread_width' => $width_mm,
                        'tread_width_inches' => $width_inches,
                        'ratio_aspect' => 0,
                        'inch' => (int)$matches[3],
                        'title' => "{$matches[1]}.{$matches[2]}R{$matches[3]}",
                        'type' => 'bias_ply'
                    ];
                } elseif ($type === 'bias_ply_simple') {
                    $width_inches = (int)$matches[1];
                    $width_mm = round($width_inches * 25.4);
                    return [
                        'tread_width' => $width_mm,
                        'tread_width_inches' => $width_inches,
                        'ratio_aspect' => 0,
                        'inch' => (int)$matches[2],
                        'title' => "{$matches[1]}R{$matches[2]}",
                        'type' => 'bias_ply'
                    ];
                }
            }
        }

        return null;
    }
}