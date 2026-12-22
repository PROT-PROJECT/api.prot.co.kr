<?php

namespace App\Utils;

class Environment
{
    /*
     * 값을 static 에 담아두지 않는다. 한 번 굳으면 런타임에 app.client_url 을 바꿔도 반영되지 않아
     * 테스트가 운영 상황을 만들 수 없다. config 조회는 배열 접근이라 캐시할 이유도 없다.
     * APP_CLIENT_URL 미설정이면 빈 문자열로 두어 str_contains 가 null 을 받지 않게 한다 (판정은 isProd 로 떨어진다)
     */
    public static function current()
    {
        return config('app.client_url') ?? '';
    }

    public static function isProd()
    {
        return !self::isLocal() && !self::isDev();
    }

    public static function isLocal()
    {
        if(str_contains(self::current(), '127.0.0.1')){
            return true;
        }
        if(str_contains(self::current(), 'localhost')){
            return true;
        }
        return false;
    }

    public static function isDev()
    {
        if(str_contains(self::current(), 'dev')){
            return true;
        }
        if(str_contains(self::current(), 'honest')){
            return true;
        }
        if(str_contains(self::current(), '201413386')){
            return true;
        }
        return false;
    }
}