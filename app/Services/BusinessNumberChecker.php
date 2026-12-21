<?php

namespace App\Services;

use App\Traits\HidesServiceKey;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class BusinessNumberChecker
{
    use HidesServiceKey;

    const URL = 'https://api.odcloud.kr/api/nts-businessman/v1/status';

    const TIMEOUT_SECONDS = 5;

    const STATUS_ACTIVE = '01';
    const STATUS_SUSPENDED = '02';
    const STATUS_CLOSED = '03';

    const CHECK_FAILED_MESSAGE = '사업자 확인에 실패했습니다. 잠시 후 다시 시도해 주세요.';

    public function getRejectedMessage(string $businessNumber): ?string
    {
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->withQueryParameters(['serviceKey' => config('services.nts.service_key')])
                ->post(self::URL, ['b_no' => [$businessNumber]]);
        } catch (ConnectionException $exception) {
            Log::warning('국세청 사업자 상태조회 연결 실패: ' . $this->hideServiceKey($exception->getMessage()));

            return self::CHECK_FAILED_MESSAGE;
        }

        $statusCode = $response->json('data.0.b_stt_cd');

        if ($response->failed() || $statusCode === null) {
            Log::warning('국세청 사업자 상태조회 실패', ['status' => $response->status(), 'body' => $this->hideServiceKey($response->body())]);

            return self::CHECK_FAILED_MESSAGE;
        }

        return match ($statusCode) {
            self::STATUS_ACTIVE => null,
            self::STATUS_SUSPENDED => '휴업 중인 사업자 등록번호입니다.',
            self::STATUS_CLOSED => '폐업한 사업자 등록번호입니다.',
            '' => '국세청에 등록되지 않은 사업자 등록번호입니다.',
            default => self::CHECK_FAILED_MESSAGE,
        };
    }
}
