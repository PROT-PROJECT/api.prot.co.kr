<?php

namespace App\Utils;

class ArrayUtils
{
    public static function isArray($arr)
    {
        if(!is_array($arr)) return false;
        foreach ($arr as $key => $value) {
            if (!is_int($key)) {
                return false;
            }
        }
        return true;
    }
}