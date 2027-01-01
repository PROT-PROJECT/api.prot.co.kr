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

    // 진위확인: 사업자 등록번호, 대표자 이름, 개업일이 국세청 등록 정보와 같은지 (valid 01 일치, 02 확인할 수 없음)
    const VALIDATE_URL = 'https://api.odcloud.kr/api/nts-businessman/v1/validate';

    const MISMATCH_MESSAGE = '사업자 등록 정보가 일치하지 않습니다. 사업자 등록번호, 대표자 이름, 개업일을 확인해 주세요.';

    const TIMEOUT_SECONDS = 5;

    // 사업자 상태 코드 (b_stt_cd)
    const STATUS_ACTIVE = '01';
    const STATUS_SUSPENDED = '02';
    const STATUS_CLOSED = '03';

    const CHECK_FAILED_MESSAGE = '사업자 확인에 실패했습니다. 잠시 후 다시 시도해 주세요.';

    // 등록 정보와 다르면 MISMATCH_MESSAGE, 같으면 null. 조회를 못 하면 상태조회와 같이 성공으로 넘기지 않는다. 응답에 이름이 실려 와 본문은 남기지 않는다
    public function getMismatchMessage(string $businessNumber, string $representative, string $openedOn): ?string
    {
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->withQueryParameters(['serviceKey' => config('services.nts.service_key')])
                ->post(self::VALIDATE_URL, ['businesses' => [[
                    'b_no' => $businessNumber,
                    'start_dt' => str_replace('-', '', $openedOn),
                    'p_nm' => $representative,
                ]]]);
        } catch (ConnectionException $exception) {
            Log::warning('국세청 사업자 진위확인 연결 실패: ' . $this->hideServiceKey($exception->getMessage()));

            return self::CHECK_FAILED_MESSAGE;
        }

        $valid = $response->json('data.0.valid');

        if ($response->failed() || !in_array($valid, ['01', '02'], true)) {
            Log::warning('국세청 사업자 진위확인 실패', ['status' => $response->status()]);

            return self::CHECK_FAILED_MESSAGE;
        }

        return $valid === '01' ? null : self::MISMATCH_MESSAGE;
    }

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
