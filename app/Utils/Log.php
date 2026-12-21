<?php

namespace App\Utils;

final class Log
{
    public static function info(...$args){
        if(Environment::isLocal()) {
            dump(...$args);
        } else {
            \Illuminate\Support\Facades\Log::info(...$args);
        }
    }

    public static function error(...$args){
        if(Environment::isLocal()) {
            dump(...$args);
        } else {
            \Illuminate\Support\Facades\Log::error(...$args);
        }
    }
    public static function debug(...$args){
        if(Environment::isLocal()) {
            dump(...$args);
        }
    }
    public static function warning(...$args){
        if(Environment::isLocal()) {
            dump(...$args);
        } else {
            \Illuminate\Support\Facades\Log::warning(...$args);
        }
    }
}