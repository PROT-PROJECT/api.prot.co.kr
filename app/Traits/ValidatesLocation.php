<?php

namespace App\Traits;

/*
 * 요청 위치(위도, 경도)를 받는 요청이 같이 쓰는 규칙과 읽기.
 * 02 센터 목록과 자세히보기(CenterRequest), 대표 헬스장 정보 저장(Owner\CenterRequest 가 CenterRequest::locationRules 로 부른다), 14 문의할 헬스장 목록(InquiryRequest)
 */
trait ValidatesLocation
{
    // 센터 좌표와 요청 위치. 위도, 경도는 같이 온다 (하나만 오면 거리를 구할 수 없다)
    public static function locationRules(): array
    {
        return [
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
        ];
    }

    // 요청 위치 [위도, 경도]. 오지 않았으면 [null, null] 이다
    public function getLocation(): array
    {
        return [
            $this->filled('latitude') ? (float) $this->latitude : null,
            $this->filled('longitude') ? (float) $this->longitude : null,
        ];
    }
}
