<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\TrainerRequest;
use App\Http\Resources\TrainerDetailResource;
use App\Models\Availability;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\Conversation;
use App\Models\Trainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

// 회원 트레이너 전체 탐색, 이름 검색, 검색필터, 등록한 트레이너(마이 트레이너), 트레이너 프로필 (06)
class TrainerController extends ApiController
{
    // 트레이너 카드의 예약 가능 시각 칩 수
    const NEXT_SLOT_COUNT = 3;

    /*
     * 지금 센터 트레이너 목록 (06 트레이너 목록 계산). is_mine 1 이면 지금 센터 명부 행과 이어진 트레이너(휴직 포함)다.
     * 예약 가능 시각은 07 빈 시간 계산(오늘부터 BOOKING_DAYS 일)이라 시간 조건과 가까운 시간순은 컬렉션에서 거르고 정렬한 뒤 나눈다.
     * 센터 트레이너는 수십 명 이하라 한 번에 읽는다. 응답 모양은 paginate 와 같다 (data, meta.total)
     */
    public function index(TrainerRequest $request)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();
        $center = $centerUser->center;

        // 이용이 정지된 트레이너는 탈퇴한 트레이너처럼 나오지 않는다
        $query = Trainer::query()
            ->whereNotSuspended()
            ->with('trainerProfile')
            ->withSatisfiedUserCount()
            ->when($request->filled('word'), function (Builder $query) use ($request) {
                $query->where('name', 'like', '%' . $request->word . '%');
            })
            // 고른 분야 중 하나라도 가진 트레이너
            ->when($request->filled('specialties'), function (Builder $query) use ($request) {
                $query->whereHas('trainerProfile', fn (Builder $profileQuery) => $profileQuery->where(function (Builder $specialtyQuery) use ($request) {
                    collect($request->specialties)->each(fn (string $specialty) => $specialtyQuery->orWhereJsonContains('specialties', $specialty));
                }));
            })
            ->when($request->filled('career_range'), function (Builder $query) use ($request) {
                $query->whereHas('trainerProfile', fn (Builder $profileQuery) => $profileQuery->whereCareerRange($request->career_range));
            });

        if ($request->boolean('is_mine')) {
            $query->whereLinkedTo($centerUser);
        } else {
            $query->whereActiveIn($center->id);
        }

        $trainers = $query->get();
        // 정렬(order_by)은 만족 회원 많은순(satisfied_user_count, 보내지 않을 때 기본값)과 가까운 시간순(next_slot)이다
        $isNextSlotOrder = $request->order_by === 'next_slot';
        [$startHour, $endHour] = [$request->filled('start_hour') ? (int) $request->start_hour : null, $request->filled('end_hour') ? (int) $request->end_hour : null];
        $perPage = (int) ($request->per_page ?? 10);
        $page = LengthAwarePaginator::resolveCurrentPage();

        // 시간 조건과 가까운 시간순은 모든 트레이너의 예약 가능 시각이 있어야 거르고 정렬한다. 아니면 그 페이지 트레이너만 계산한다
        if ($startHour !== null || $isNextSlotOrder) {
            $trainers->each(fn (Trainer $trainer) => $trainer->nextSlots = self::getNextSlots($trainer, $center, $startHour, $endHour));
            $trainers = $trainers->reject(fn (Trainer $trainer) => $startHour !== null && $trainer->nextSlots === []);
        }

        $pageTrainers = self::sortTrainers($trainers, $isNextSlotOrder)->forPage($page, $perPage)->values();
        $pageTrainers->each(fn (Trainer $trainer) => $trainer->nextSlots ??= self::getNextSlots($trainer, $center, $startHour, $endHour));

        $paginator = new LengthAwarePaginator($pageTrainers, $trainers->count(), $perPage, $page, [
            'path' => $request->url(),
            'query' => $request->query(),
        ]);

        return TrainerDetailResource::collection($paginator);
    }

    /** 트레이너 프로필 (자격증, 퇴사하지 않은 소속 센터, 만족한 회원 수). 소속 센터 is_current 는 회원의 지금 센터 기준이다
     */
    public function show(Trainer $trainer)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();
        $center = $this->getTrainerViewingCenterOrFail($trainer);
        $trainer->loadTrainerDetail($center->id)->setAttribute('can_message', (int) Conversation::canEnter($trainer->id, $centerUser->id));

        return $this->success(TrainerDetailResource::make($trainer));
    }

    /*
     * 오늘부터 BOOKING_DAYS 일 안의 예약 가능 시작 시각(Y-m-d H:i:s) 앞 3개, 이른 순 (카드 칩). 수업 시간 없이 가능시간의 예약 단위로 만든다 (07 Availability::getFreeSlots).
     * 시간 조건이 있으면 시작 시각이 start_hour:00 이상 end_hour:00 미만인 칸만 남긴다. 3개를 채우면 뒤 날짜는 계산하지 않는다.
     * 그 센터에서 예약할 수 없는 트레이너(등록한 트레이너의 휴직 담당 트레이너)는 휴직 전 가능시간이 남아 있어도 칸이 없다 (예약 옵션도 막힌다, 07)
     */
    private static function getNextSlots(Trainer $trainer, Center $center, ?int $startHour, ?int $endHour): array
    {
        if (!CenterTrainer::isBookable($center->id, $trainer)) {
            return [];
        }

        // 날짜마다 읽으면 시간 조건 검색에서 트레이너 수 x 기간만큼 조회해서, 기간 전체를 한 번에 읽는다
        $from = today();
        $availabilities = Availability::getCenterAvailabilities($trainer, $center, $from, $from->copy()->addDays(Availability::BOOKING_DAYS - 1));
        $busyRanges = Availability::getBusyRanges($trainer->id, $from, $from->copy()->addDays(Availability::BOOKING_DAYS));
        $slots = [];

        for ($offset = 0; $offset < Availability::BOOKING_DAYS && count($slots) < self::NEXT_SLOT_COUNT; $offset++) {
            $date = today()->addDays($offset);

            foreach (Availability::getFreeSlots($trainer, $center, $date, availabilities: $availabilities, busyRanges: $busyRanges) as $time) {
                $isOutOfHours = $startHour !== null
                    && ($time < sprintf('%02d:00', $startHour) || $time >= sprintf('%02d:00', $endHour));

                if (!$isOutOfHours) {
                    $slots[] = $date->copy()->setTimeFromTimeString($time)->format('Y-m-d H:i:s');
                }
            }
        }

        return array_slice($slots, 0, self::NEXT_SLOT_COUNT);
    }

    // 만족 회원 많은순은 만족한 회원 수 내림차순, 가까운 시간순은 첫 예약 가능 시각 오름차순(칸이 없으면 맨 뒤). 같으면 id 오름차순
    private static function sortTrainers(Collection $trainers, bool $isNextSlotOrder): Collection
    {
        return $trainers->sort(function (Trainer $trainer, Trainer $other) use ($isNextSlotOrder) {
            if ($isNextSlotOrder) {
                $firstSlot = $trainer->nextSlots[0] ?? null;
                $otherFirstSlot = $other->nextSlots[0] ?? null;

                return [$firstSlot === null, $firstSlot, $trainer->id] <=> [$otherFirstSlot === null, $otherFirstSlot, $other->id];
            }

            return [(int) $other->satisfied_user_count, $trainer->id] <=> [(int) $trainer->satisfied_user_count, $other->id];
        });
    }
}
