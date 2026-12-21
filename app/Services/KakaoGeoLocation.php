<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class KakaoGeoLocation
{
    protected $domain = "https://dapi.kakao.com/v2/local/search";

    public function getCoordinateFromAddress($address)
    {
        $url = $this->domain."/address.json";

        $response = Http::withoutVerifying()->withHeaders([
            'Authorization' => 'KakaoAK ' . config('services.kakao.api_key'),
        ])->get($url, ['query' => $address]);

        $data = $response->json();

        if(!isset($data['documents']) || empty($data['documents'][0])) {
            Log::notice('주소조회실패 : '.$address);

            return [
                'success' => false,
                'message' => '조회에 실패하였습니다.',
                'data' => $data,
            ];
        }

        return [
            'success' => true,
            'data' => [
                'lat' => $data['documents'][0]['y'],
                'lng' => $data['documents'][0]['x'],
                'city' => $data['documents'][0]['road_address']['region_1depth_name'],
                'county' => $data['documents'][0]['road_address']['region_2depth_name'],
                'town' => $data['documents'][0]['road_address']['region_3depth_name'],
            ]
        ];
    }
}