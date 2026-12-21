<?php

namespace App\Services;

use App\Models\Holiday;
use App\Traits\HidesServiceKey;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class HolidaySync
{
    use HidesServiceKey;

    const URL = 'https://apis.data.go.kr/B090041/openapi/service/SpcdeInfoService/getRestDeInfo';

    const TIMEOUT_SECONDS = 10;

    const MAX_ATTEMPTS = 3;

    const RETRY_DELAY_MILLISECONDS = 1000;

    const ROWS = 100;

    const RESULT_CODE_SUCCESS = '00';

    const FAILED_MESSAGE = '공휴일을 받지 못했습니다.';

    public function sync(int $year): int
    {
        return collect($this->getHolidays($year))
            ->where('isHoliday', 'Y')
            ->map(fn (array $holiday) => Holiday::query()->firstOrCreate(
                ['date' => Carbon::parse((string) $holiday['locdate'])->toDateString()],
                ['name' => Str::substr($holiday['dateName'], 0, Holiday::NAME_MAX_LENGTH)],
            ))
            ->where('wasRecentlyCreated', true)
            ->count();
    }

    private function getHolidays(int $year): array
    {
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->retry(self::MAX_ATTEMPTS, self::RETRY_DELAY_MILLISECONDS, fn ($exception) => $exception instanceof ConnectionException, throw: false)
                ->get(self::URL, [
                    'serviceKey' => config('services.nts.service_key'),
                    'solYear' => $year,
                    'numOfRows' => self::ROWS,
                    '_type' => 'json',
                ]);
        } catch (ConnectionException $exception) {
            throw new RuntimeException(self::FAILED_MESSAGE . ' ' . $this->hideServiceKey($exception->getMessage()));
        }

        if ($response->json('response.header.resultCode') !== self::RESULT_CODE_SUCCESS) {
            throw new RuntimeException(self::FAILED_MESSAGE . " HTTP {$response->status()} " . Str::limit($this->hideServiceKey($response->body()), 300));
        }

        $holidays = $response->json('response.body.items.item', []);

        return isset($holidays['locdate']) ? [$holidays] : $holidays;
    }
}
