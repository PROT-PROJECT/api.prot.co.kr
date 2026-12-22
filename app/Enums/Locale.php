<?php


namespace App\Enums;


final class Locale extends Enum
{
    // 프로젝트 제공 언어에 맞게 상수를 추가한다 (프론트 로케일 규칙과 같은 값 유지, 소문자 BCP 47)
    const KO = "ko";

    /*
     * 기준 언어. 지원하지 않는 언어로 요청이 오면 폴백하는 언어다.
     * 상수가 아니라 메서드로 둔다: 상수로 추가하면 getValues() 가 리플렉션으로 상수를 훑어 기준 언어가 두 번 들어간다.
     * config('app.locale') 을 기본값으로 쓰면 안 된다. App::setLocale() 이 그 설정값 자체를 덮어쓰기 때문에
     * 프로세스를 재사용하는 환경에서는 앞 요청이 정한 언어가 기본값 자리에 눌러앉는다
     */
    public static function getDefault(): string
    {
        return self::KO;
    }

    public static function getLabel($value)
    {
        $items = [
            self::KO => '한국어',
        ];
        return $items[$value] ?? null;
    }
}
