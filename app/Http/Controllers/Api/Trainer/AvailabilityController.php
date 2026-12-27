<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\AvailabilityRepeat;
use App\Enums\LessonStatus;
use App\Enums\NotificationType;
use App\Enums\Weekday;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\AvailabilityRequest;
use App\Http\Resources\AvailabilityResource;
use App\Http\Resources\LessonResource;
use App\Models\Availability;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\CenterTrainer;
use App\Models\Lesson;
use App\Models\Trainer;
use App\Models\User;
use App\Services\Notifier;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/*
 * 트레이너 일정 (주간 일정, 가능시간 등록 시트, 등록 완료 모달). 지금 센터의 가능시간을 다룬다.
 * 수정, 삭제는 이미 잡힌 수업과 신청에 손대지 않는다. 새 신청만 바뀐 시간을 따른다
 */
class AvailabilityController extends ApiController
{
    const NOT_MY_AVAILABILITY_MESSAGE = '지금 센터의 내 가능시간이 아닙니다.';

    /** 그 주 월 ~ 일의 가능 칸(지금 센터 가능시간을 날짜별로 펼친 칸)과 수업 마감 칸(지금 센터의 CANCELED 가 아닌 수업, 회원 이름). 머리 "5월 12일 ~ 18일" 은 started_on, ended_on 이다
     */
    public function index(AvailabilityRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();
        $monday = Weekday::getMonday(Carbon::parse($request->date ?? 'today'));
        $sunday = $monday->copy()->addDays(6);

        $availabilityQuery = Availability::query()
            ->where('trainer_id', auth()->id())
            ->where('center_id', $center->id);

        $lessons = Lesson::query()
            ->with('centerUser')
            ->where('trainer_id', auth()->id())
            ->where('center_id', $center->id)
            ->where('status', '!=', LessonStatus::CANCELED)
            ->whereBetween('scheduled_started_at', [$monday->format('Y-m-d H:i:s'), $sunday->copy()->endOfDay()->format('Y-m-d H:i:s')])
            ->orderBy('scheduled_started_at')
            ->orderBy('id')
            ->get();

        return $this->success([
            'started_on' => $monday->toDateString(),
            'ended_on' => $sunday->toDateString(),
            'availabilities' => Availability::getWeekCells($availabilityQuery, $monday, true),
            'lessons' => LessonResource::collection($lessons),
        ]);
    }

    /** 가능시간 등록. 첫 날짜는 서버가 정하고, 회원에게 바뀐 시간 알림을 켜면 지금 센터의 내 회원에게 알림이 간다
     */
    public function store(AvailabilityRequest $request)
    {
        return $this->saveAvailability($request, null);
    }

    public function update(AvailabilityRequest $request, Availability $availability)
    {
        return $this->saveAvailability($request, $availability);
    }

    public function destroy(AvailabilityRequest $request, Availability $availability)
    {
        if ($availability->trainer_id !== auth()->id() || $availability->center_id !== auth()->user()->getCurrentCenter()?->id) {
            return $this->failed(self::NOT_MY_AVAILABILITY_MESSAGE);
        }

        $date = $this->getOccurrence($request, $availability);

        if (is_string($date)) {
            return $this->failed($date);
        }

        DB::transaction(fn () => $date ? $availability->cutAt($date, $request->scope === 'ONCE') : $availability->delete());

        return $this->success();
    }

    // 적용 범위를 고른 반복 시간의 그 날짜. 범위가 없거나 반복이 아니면 null, 그 날짜에 없는 시간이면 안내 문구
    private function getOccurrence(AvailabilityRequest $request, Availability $availability): Carbon|string|null
    {
        if (!$request->scope || $availability->repeat_type === AvailabilityRepeat::THIS_WEEK) {
            return null;
        }

        $date = Carbon::parse($request->occurrence_date);

        return $availability->occursOn($date) ? $date : '그 날짜에는 이 가능시간이 없습니다.';
    }

    private function saveAvailability(AvailabilityRequest $request, ?Availability $saved)
    {
        $result = DB::transaction(function () use ($request, $saved) {
            // 같은 트레이너의 동시 등록이 줄을 서게 계정 행을 잡은 뒤 겹침을 확인한다
            $trainer = Trainer::query()->lockForUpdate()->findOrFail(auth()->id());
            $center = $trainer->getCurrentCenter();

            // 휴직 중인 센터에는 가능시간을 열지 않는다 (회원은 활동중 트레이너만 예약한다)
            if (!$center || !CenterTrainer::query()->whereActive($center->id, $trainer->id)->exists()) {
                return Center::NOT_SELECTED_MESSAGE;
            }

            if ($request->end_time <= $request->start_time) {
                return '끝 시간은 시작 시간보다 늦어야 합니다.';
            }

            if ($saved !== null && ($saved->trainer_id !== $trainer->id || $saved->center_id !== $center->id)) {
                return self::NOT_MY_AVAILABILITY_MESSAGE;
            }

            // 요일과 반복이 그대로면 첫 날짜를 지킨다 (격주의 주 순서가 바뀌지 않게)
            $date = $saved === null ? null : $this->getOccurrence($request, $saved);

            if (is_string($date)) {
                return $date;
            }

            // 이번 일정만 고치면 그날 하루짜리 시간이 되고, 이후 일정도 고치면 그날부터 새 반복이 된다
            $isOnce = $date !== null && $request->scope === 'ONCE';
            $repeatType = $isOnce ? AvailabilityRepeat::THIS_WEEK : $request->repeat_type;
            $isSameCycle = $date === null && $saved !== null && $saved->day === $request->day && $saved->repeat_type === $repeatType;
            $availability = $date === null && $saved !== null ? $saved : new Availability(['trainer_id' => $trainer->id, 'center_id' => $center->id]);
            $availability->fill([
                'day' => $request->day,
                'start_time' => $request->start_time,
                'end_time' => $request->end_time,
                'repeat_type' => $repeatType,
                'slot_minutes' => (int) $request->slot_minutes,
            ]);

            if ($availability->getLengthMinutes() < $availability->slot_minutes) {
                return '가능시간이 예약 단위보다 짧습니다.';
            }

            $isThisWeek = $repeatType === AvailabilityRepeat::THIS_WEEK;

            if ($isOnce && $request->day !== Weekday::of($date)) {
                return '이번 일정만 고칠 때는 요일을 바꿀 수 없어요.';
            }

            if ($date !== null) {
                // 고른 날짜의 주에서 새 요일을 잡고, 그날이 이미 지난 쪽이면 다음 차례로 넘긴다 (격주의 주 순서를 지킨다)
                $firstDate = Weekday::getMonday($date);

                while (Weekday::of($firstDate) !== $request->day) {
                    $firstDate->addDay();
                }

                if ($firstDate->toDateString() < $date->toDateString()) {
                    $firstDate->addWeeks($repeatType === AvailabilityRepeat::BIWEEKLY ? 2 : 1);
                }

                $startedOn = $firstDate->toDateString();
            } else {
                $startedOn = $isSameCycle ? $availability->started_on : Availability::getFirstDate($request->day, $repeatType)->toDateString();
            }

            if ($isThisWeek && $startedOn < today()->toDateString()) {
                return '이번 주에 이미 지난 요일입니다.';
            }

            // 이번 주만은 보낸 종료일을 버리고 첫 날짜 하루만 연다
            $endedOn = $isThisWeek ? $startedOn : $request->ended_on;

            if ($endedOn < $startedOn) {
                return '종료일은 첫 날짜보다 빠를 수 없습니다.';
            }

            $availability->fill(['started_on' => $startedOn, 'ended_on' => $endedOn]);

            // 센터와 상관없이 끝나지 않은 내 가능시간과 함께 열리는 날에 시간이 겹치면 막는다 (트레이너는 같은 시각에 두 센터에 있을 수 없다)
            $isOverlapped = Availability::query()
                ->where('trainer_id', $trainer->id)
                ->where('day', $availability->day)
                ->where('ended_on', '>=', today()->toDateString())
                ->when($saved !== null, fn (Builder $query) => $query->whereKeyNot($saved->id))
                ->get()
                ->contains(fn (Availability $other) => $availability->overlaps($other));

            if ($isOverlapped) {
                return Availability::OVERLAPPED_MESSAGE;
            }

            if ($date !== null) {
                $saved->cutAt($date, $isOnce);
            }

            $availability->save();

            if ($request->boolean('notify_users')) {
                $users = User::query()
                    ->whereIn('id', CenterUser::query()
                        ->where('center_id', $center->id)
                        ->whereNotNull('user_id')
                        ->whereHas('trainerUsers', fn (Builder $trainerUserQuery) => $trainerUserQuery->where('trainer_id', $trainer->id))
                        ->select('user_id'))
                    ->get();

                Notifier::send($users, NotificationType::AVAILABILITY_CHANGED, "{$trainer->name} 트레이너", 'PT 가능시간이 바뀌었어요', $availability);
            }

            return $availability;
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(AvailabilityResource::make($result->refresh()->load('center')));
    }
}
