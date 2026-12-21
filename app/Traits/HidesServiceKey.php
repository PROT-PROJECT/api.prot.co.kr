<?php

namespace App\Traits;

use Illuminate\Support\Str;

trait HidesServiceKey
{
    private function hideServiceKey(string $text): string
    {
        $text = preg_replace('/(https?:\/\/[^\s?]+)\?\S*/', '$1', $text);
        $serviceKey = (string) config('services.nts.service_key');

        if ($serviceKey === '') {
            return $text;
        }

        return Str::replace([$serviceKey, rawurlencode($serviceKey), urlencode($serviceKey)], '***', $text);
    }
}
