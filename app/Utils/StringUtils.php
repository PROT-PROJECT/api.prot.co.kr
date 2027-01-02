<?php

namespace App\Utils;

use Carbon\Carbon;
use Illuminate\Support\Str;

class StringUtils
{
    // 조사 표기 => [앞 글자에 받침이 있을 때, 없을 때]
    private const JOSA_PAIRS = [
        '(은)는' => ['은', '는'],
        '(이)가' => ['이', '가'],
        '(을)를' => ['을', '를'],
        '(와)과' => ['과', '와'],
    ];

    private static $codeFactory = null;

    // 빈 값(null, '')만 null 로 돌려준다. empty() 로 판정하던 때는 '0' 도 null 이 되어 휴대폰 "0" 가입, 로그인이 500 으로 끝났다 (removeHyphen 과 같은 이유)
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

    /*
     * 빈 값(null, '')만 null 로 돌려준다. empty() 로 판정하던 때는 문자열 '0' 도 null 이 됐다 (2026-11-11 사용자 지시로 이 문제만 고침).
     * blank() 를 쓰지 않는 이유: 공백만 있는 값까지 빈 값으로 봐서 그 결과가 '' 에서 null 로 바뀐다
     */
    public static function removeHyphen(?string $contact)
    {
        if ($contact === null || $contact === '') return null;
        return preg_replace('/[\s-]+/', '', $contact);
    }

    // 숫자만 저장한 연락처에 하이픈을 넣는다 (프론트 lib/util/utils.js 의 addHyphen 과 같은 모양). 나눌 자리를 알 수 없는 번호는 그대로 돌려준다
    public static function addHyphen(string $contact): string
    {
        return match (true) {
            // 서울 지역번호 (02-123-4567, 02-1234-5678)
            Str::startsWith($contact, '02') => Str::replaceMatches('/^(02)(\d{3,4})(\d{4})$/', '$1-$2-$3', $contact),
            // 전국 대표번호 (1588-1234)
            Str::startsWith($contact, '1') && Str::length($contact) === 8 => Str::replaceMatches('/^(\d{4})(\d{4})$/', '$1-$2', $contact),
            // 휴대폰과 그 밖의 지역번호 (010-1234-5678, 031-123-4567)
            default => Str::replaceMatches('/^(\d{3})(\d{3,4})(\d{4})$/', '$1-$2-$3', $contact),
        };
    }

    public static function replaceAllSpaces(?string $text)
    {
        if (empty($text)) return null;
        return preg_replace('/\s+/', '', $text);
    }

    // 테스트에서 나올 코드를 정한다 (Str::createRandomStringsUsing 과 같은 방식). null 을 넘기면 다시 무작위로 만든다
    public static function createCodesUsing(?callable $factory): void
    {
        self::$codeFactory = $factory;
    }

    // 센터 가입 코드, 트레이너 코드 모양의 무작위 글자. 겹치는지는 부르는 쪽이 확인한다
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

    // 겹치지 않는 코드. $exists 가 이미 쓰인 코드인지 알려 준다 (센터 가입 코드, 트레이너 코드)
    public static function uniqueCode(callable $exists): string
    {
        do {
            $code = self::randomCode();
        } while ($exists($code));

        return $code;
    }

    // 입력한 코드를 저장된 코드와 비교할 모양으로 바꾼다. "sf-7k2p" 처럼 소문자나 하이픈이 섞여 와도 된다
    public static function normalizeCode(string $code): string
    {
        return preg_replace('/[^A-Z0-9]/', '', Str::upper($code));
    }

    // 이름의 첫 글자만 남기고 나머지 글자를 ○ 로 바꾼다 ("이도윤" → "이○○"). 한 글자 이름은 ○ 하나다 (06 회원에게 보이는 리뷰 작성자)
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

    // 글자를 소리 내어 읽었을 때 받침으로 끝나는지. 한글은 종성, 숫자와 영문은 읽는 소리로 본다. 그 밖의 글자는 알 수 없어 null
    private static function hasFinalConsonant(string $character): ?bool
    {
        if (Str::isMatch('/^[가-힣]$/u', $character)) {
            return (mb_ord($character) - mb_ord('가')) % 28 !== 0;
        }
        if (ctype_digit($character)) {
            // 0 영, 1 일, 3 삼, 6 육, 7 칠, 8 팔
            return in_array($character, ['0', '1', '3', '6', '7', '8'], true);
        }
        if (Str::isMatch('/^[A-Za-z]$/', $character)) {
            // L 엘, M 엠, N 엔, R 알
            return in_array(Str::upper($character), ['L', 'M', 'N', 'R'], true);
        }
        return null;
    }

    public static function parseTireSpec($value)
    {
        $patterns = [
            // 기존 형식: 215/55R17
            '/^(\d{3})\/(\d{2})[rR](\d{2})$/' => 'full',
            // 편평비 생략 형식: 195R15, 145R13C (편평비 0 기본값, C는 상용차용 타이어 표시)
            '/^(\d{3})[rR](\d{2})[cC]?$/' => 'short',
            // 공백으로 구분된 형식: 215 55 17
            '/^(\d{3})\s+(\d{2})\s+(\d{2})$/' => 'full',
            // 편평비 생략 공백 형식: 195 15 (편평비 0 기본값)
            '/^(\d{3})\s+(\d{2})$/' => 'short',
            // 붙어있는 형식: 2155517
            '/^(\d{3})(\d{2})(\d{2})$/' => 'full',
            // 편평비 생략 형식: 19515
            '/^(\d{3})(\d{2})$/' => 'short',

            // 바이어스 플라이 형식: 5.00R12, 7.50R16 등
            '/^(\d{1,2})\.(\d{2})[rR](\d{2})$/' => 'bias_ply',
            // 바이어스 플라이 형식 (소수점 없음): 5R12, 7R16 등
            '/^(\d{1,2})[rR](\d{2})$/' => 'bias_ply_simple',
        ];

        // 각 패턴에 대해 순차적으로 매칭 시도
        foreach ($patterns as $pattern => $type) {
            if (preg_match($pattern, $value, $matches)) {
                if ($type === 'full') {
                    // 편평비가 있는 형식
                    return [
                        'tread_width' => (int)$matches[1],
                        'ratio_aspect' => (int)$matches[2],
                        'inch' => (int)$matches[3],
                        'title' => "{$matches[1]}/{$matches[2]}R{$matches[3]}",
                        'type' => 'radial'
                    ];
                } elseif ($type === 'short') {
                    // 편평비가 생략된 형식
                    return [
                        'tread_width' => (int)$matches[1],
                        'ratio_aspect' => 0,
                        'inch' => (int)$matches[2],
                        'title' => "{$matches[1]}R{$matches[2]}",
                        'type' => 'radial'
                    ];
                } elseif ($type === 'bias_ply') {
                    // 바이어스 플라이 형식 (인치 단위 폭)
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
                    // 바이어스 플라이 형식 (소수점 없음)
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