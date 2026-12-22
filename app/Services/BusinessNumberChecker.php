<?php

namespace App\Services;

use App\Traits\HidesServiceKey;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/*
 * 국세청 사업자등록 상태조회 (공공데이터포털 nts-businessman). 센터 가입은 계속사업자만 받는다 (정해야할것 01-E).
 * 서비스 키는 .env 의 NTS_SERVICE_KEY 에 공공데이터포털 일반 인증키(Decoding)를 넣는다
 */
class BusinessNumberChecker
{
    use HidesServiceKey;

    const URL = 'https://api.odcloud.kr/api/nts-businessman/v1/status';

    const TIMEOUT_SECONDS = 5;

    // 사업자 상태 코드 (b_stt_cd)
    const STATUS_ACTIVE = '01';
    const STATUS_SUSPENDED = '02';
    const STATUS_CLOSED = '03';

    const CHECK_FAILED_MESSAGE = '사업자 확인에 실패했습니다. 잠시 후 다시 시도해 주세요.';

    // 가입할 수 없는 사업자 등록번호면 그 이유, 계속사업자면 null. 국세청 응답이 없거나 오류면 성공으로 넘기지 않는다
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
            // 국세청에 없는 번호는 상태 코드가 비어 온다 (tax_type: 국세청에 등록되지 않은 사업자등록번호입니다)
            '' => '국세청에 등록되지 않은 사업자 등록번호입니다.',
            default => self::CHECK_FAILED_MESSAGE,
        };
    }
}
