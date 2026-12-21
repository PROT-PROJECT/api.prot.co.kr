<?php

namespace App\Utils;

class UUID
{
    public static function generate(){
        return str_replace("-", "", \Faker\Provider\Uuid::uuid());
    }
}