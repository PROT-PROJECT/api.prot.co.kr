<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Models\Consultation;
use App\Models\Holiday;
use App\Traits\HidesServiceKey;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/*
 * 공공데이터포털 한국천문연구원 특일 정보 API 에서 한 해 공휴일을 받아 Holiday 에 등록한다 (holidays:sync, 사용자 지시 12-14, 정해야할것 00-12)
 * 없는 날짜만 더한다. 이미 있는 날짜는 이름을 그대로 두고, 특일 정보에 없는 날짜도 지우지 않는다
 * 서비스 키는 사업자 상태조회와 같은 공공데이터포털 키(services.nts.service_key)다. 키를 받은 계정으로 특일 정보 활용신청이 되어 있어야 한다 (2년마다 연장)
 */
class HolidaySync
{
    use HidesServiceKey;

    const URL = 'https://apis.data.go.kr/B090041/openapi/service/SpcdeInfoService/getRestDeInfo';

    const TIMEOUT_SECONDS = 10;

    const MAX_ATTEMPTS = 3;

    const RETRY_DELAY_MILLISECONDS = 1000;

    // 한 해 공휴일(20여 일)이 한 페이지에 다 오는 수
    const ROWS = 100;

    const RESULT_CODE_SUCCESS = '00';

    const FAILED_MESSAGE = '공휴일을 받지 못했습니다.';

    // 새로 등록한 날 수
    public function sync(int $year): int
    {
        $created = collect($this->getHolidays($year))
            ->where('isHoliday', 'Y')
            ->map(fn (array $holiday) => Holiday::query()->firstOrCreate(
                ['date' => Carbon::parse((string) $holiday['locdate'])->toDateString()],
                // 명칭은 50자까지 올 수 있고 holidays.name 은 20자다
                ['name' => Str::substr($holiday['dateName'], 0, Holiday::NAME_MAX_LENGTH)],
            ))
            ->where('wasRecentlyCreated', true);

        $this->notifyConsultations($created->pluck('date')->all());

        return $created->count();
    }

    // 새로 공휴일이 된 날에 이미 받은 상담 신청은 취소하지 않고 대표에게 알린다. 알리지 못해도 등록은 그대로 둔다
    private function notifyConsultations(array $dates): void
    {
        $today = now()->toDateString();

        foreach ($dates as $value) {
            $date = Carbon::parse($value)->toDateString();

            if ($date < $today) {
                continue;
            }

            try {
                Consultation::query()->occupyingSlot()->upcoming()->whereHas('center')->whereDate('visited_at', $date)->with(['center.owner', 'centerUser'])->get()
                    ->each(fn (Consultation $consultation) => Notifier::sendToOwner(
                        $consultation->center,
                        NotificationType::OWNER_CONSULTATION_REQUESTED,
                        '공휴일이 된 날의 상담 신청이 있어요.',
                        $consultation->centerUser->name . ' · ' . Carbon::parse($consultation->visited_at)->format('n월 j일 H:i'),
                        $consultation,
                    ));
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    // 정상 응답이 아니면 예외를 낸다. 0건으로 넘기면 공휴일이 빠진 채 평일 운영 시간, 상담 시간이 나간다
    private function getHolidays(int $year): array
    {
        try {
            // 연결이 가끔 끊겨서(cURL error 35) 연결 실패만 다시 보낸다. 키 오류 같은 응답은 다시 보내도 같다
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->retry(self::MAX_ATTEMPTS, self::RETRY_DELAY_MILLISECONDS, fn ($exception) => $exception instanceof ConnectionException, throw: false)
                ->get(self::URL, [
                    'serviceKey' => config('services.nts.service_key'),
                    'solYear' => $year,
                    'numOfRows' => self::ROWS,
                    '_type' => 'json',
                ]);
        } catch (ConnectionException $exception) {
            // 원래 예외를 이어 붙이면 로그에 서비스 키가 든 요청 주소가 남아서 가린 문구만 넘긴다
            throw new RuntimeException(self::FAILED_MESSAGE . ' ' . $this->hideServiceKey($exception->getMessage()));
        }

        // 키 오류(403)와 제공 기관 오류는 결과 코드가 없거나 00 이 아니다
        if ($response->json('response.header.resultCode') !== self::RESULT_CODE_SUCCESS) {
            throw new RuntimeException(self::FAILED_MESSAGE . " HTTP {$response->status()} " . Str::limit($this->hideServiceKey($response->body()), 300));
        }

        // 0건이면 items 가 빈 글자라 item 이 없고, 1건이면 배열이 아니라 객체로 온다
        $holidays = $response->json('response.body.items.item', []);

        return isset($holidays['locdate']) ? [$holidays] : $holidays;
    }
}
