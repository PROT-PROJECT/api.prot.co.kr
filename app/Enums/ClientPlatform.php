<?php

namespace App\Enums;

use App\Utils\Constants;
use Illuminate\Http\Request;

final class ClientPlatform extends Enum
{
    const IOS = 'IOS';
    const ANDROID = 'ANDROID';
    const WEB = 'WEB';

    public static function getLabel($value)
    {
        $items = [
            self::IOS => 'iOS 앱',
            self::ANDROID => 'Android 앱',
            self::WEB => '웹',
        ];
        return $items[$value] ?? null;
    }

    public static function getAppValues(): array
    {
        return [self::IOS, self::ANDROID];
    }

    public static function fromRequest(Request $request): ?string
    {
        $platform = $request->header(Constants::CLIENT_PLATFORM_HEADER);

        return in_array($platform, self::getValues(), true) ? $platform : null;
    }
}
