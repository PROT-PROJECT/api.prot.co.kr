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

class AvailabilityController extends ApiController
{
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
            'availabilities' => Availability::getWeekCells($availabilityQuery, $monday),
            'lessons' => LessonResource::collection($lessons),
        ]);
    }

    public function store(AvailabilityRequest $request)
    {
        $result = DB::transaction(function () use ($request) {
            $trainer = Trainer::query()->lockForUpdate()->findOrFail(auth()->id());
            $center = $trainer->getCurrentCenter();

            if (!$center || !CenterTrainer::query()->whereActive($center->id, $trainer->id)->exists()) {
                return Center::NOT_SELECTED_MESSAGE;
            }

            if ($request->end_time <= $request->start_time) {
                return '끝 시간은 시작 시간보다 늦어야 합니다.';
            }

            $availability = new Availability([
                'trainer_id' => $trainer->id,
                'center_id' => $center->id,
                'day' => $request->day,
                'start_time' => $request->start_time,
                'end_time' => $request->end_time,
                'repeat_type' => $request->repeat_type,
                'slot_minutes' => (int) $request->slot_minutes,
            ]);

            if ($availability->getLengthMinutes() < $availability->slot_minutes) {
                return '가능시간이 예약 단위보다 짧습니다.';
            }

            $isThisWeek = $request->repeat_type === AvailabilityRepeat::THIS_WEEK;
            $startedOn = Availability::getFirstDate($request->day, $request->repeat_type)->toDateString();

            if ($isThisWeek && $startedOn < today()->toDateString()) {
                return '이번 주에 이미 지난 요일입니다.';
            }

            $endedOn = $isThisWeek ? $startedOn : $request->ended_on;

            if ($endedOn < $startedOn) {
                return '종료일은 첫 날짜보다 빠를 수 없습니다.';
            }

            $availability->fill(['started_on' => $startedOn, 'ended_on' => $endedOn]);

            $isOverlapped = Availability::query()
                ->where('trainer_id', $trainer->id)
                ->where('day', $availability->day)
                ->where('ended_on', '>=', today()->toDateString())
                ->get()
                ->contains(fn (Availability $other) => $availability->overlaps($other));

            if ($isOverlapped) {
                return Availability::OVERLAPPED_MESSAGE;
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
