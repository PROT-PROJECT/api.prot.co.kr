<?php

namespace App\Utils;

class Environment
{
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