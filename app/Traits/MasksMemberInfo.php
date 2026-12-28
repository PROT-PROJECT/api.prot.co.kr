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
        // 문의는 원문을 열어도 연락처를 가린다 (가리지 않은 연락처는 별도 승인자가 필요하다)
        $isMasked = self::masksMemberInfo($request) || $request->is('api/admin/inquiries/*/original');

        return $isMasked && $contact !== null ? StringUtils::maskContact($contact) : $contact;
    }
}
