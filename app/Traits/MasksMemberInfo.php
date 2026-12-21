<?php

namespace App\Traits;

use App\Models\User;
use App\Utils\StringUtils;
use Illuminate\Http\Request;

trait MasksMemberInfo
{
    protected static function masksMemberInfo(Request $request): bool
    {
        return $request->is('api/admin/*') && !$request->is('api/admin/*/*/original');
    }

    protected static function toMemberName(string $name, Request $request): string
    {
        return self::masksMemberInfo($request) && $name !== User::ERASED_NAME ? StringUtils::maskNameMiddle($name) : $name;
    }

    protected static function toMemberContact(?string $contact, Request $request): ?string
    {
        return self::masksMemberInfo($request) && $contact !== null ? StringUtils::maskContact($contact) : $contact;
    }
}
