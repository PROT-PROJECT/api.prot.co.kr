<?php

namespace App\Traits;

use Illuminate\Support\Str;

// 공공데이터포털 API 를 부르는 서비스가 쓴다 (사업자 상태조회 BusinessNumberChecker, 공휴일 HolidaySync). 두 API 가 같은 서비스 키를 쓴다
trait HidesServiceKey
{
    /*
     * 로그에 서비스 키가 남지 않게 한다. Guzzle 연결 실패 문구는 끝에 요청 주소를 쿼리째 붙여서 주소의 쿼리를 지우고,
     * 다른 모양으로 실려 와도 남지 않게 키 자체(인코딩한 모양 포함)도 가린다
     */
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
