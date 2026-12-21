<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\LessonStatus;
use App\Enums\Weekday;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\DashboardRequest;
use App\Http\Resources\LessonJournalResource;
use App\Models\Availability;
use App\Models\CenterTrainer;
use App\Models\CenterUser;
use App\Models\CheckIn;
use App\Models\Inquiry;
use App\Models\Lesson;
use App\Models\LessonJournal;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Utils\MathUtils;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

class DashboardController extends ApiController
{
    public function index(DashboardRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $startedOn = Carbon::parse($request->started_at ?? today()->startOfMonth())->toDateString();
        $endedOn = Carbon::parse($request->ended_at ?? today())->toDateString();
        $previousStartedOn = Carbon::parse($startedOn)->subMonthNoOverflow()->toDateString();
        $previousEndedOn = Carbon::parse($endedOn)->subMonthNoOverflow()->toDateString();
        $endedAt = Carbon::parse($endedOn)->endOfDay();
        $previousEndedAt = Carbon::parse($previousEndedOn)->endOfDay();

        $appUserCount = CenterUser::countLinkedAt($center->id, $endedAt);
        $ptTicketCount = PtTicket::countCreatedWithin($center->id, $startedOn, $endedOn);
        $checkInCount = CheckIn::countOn($center->id, $endedOn);
        $pendingInquiryCount = Inquiry::countPendingOf($center->id, $endedAt);

        return $this->success([
            'started_at' => $startedOn,
            'ended_at' => $endedOn,
            'app_user_count' => $appUserCount,
            'app_user_change' => $appUserCount - CenterUser::countLinkedAt($center->id, $previousEndedAt),
            'pt_ticket_count' => $ptTicketCount,
            'pt_ticket_change_rate' => MathUtils::getChangeRate($ptTicketCount, PtTicket::countCreatedWithin($center->id, $previousStartedOn, $previousEndedOn)),
            'check_in_count' => $checkInCount,
            'check_in_change_rate' => MathUtils::getChangeRate($checkInCount, CheckIn::countOn($center->id, $previousEndedOn)),
            'pending_inquiry_count' => $pendingInquiryCount,
            'pending_inquiry_change' => $pendingInquiryCount - Inquiry::countPendingOf($center->id, $previousEndedAt),
        ]);
    }

    public function trainerTimetable()
    {
        $center = $this->getCurrentCenterOrFail();
        $today = today();

        $lessons = Lesson::query()
            ->with('trainer')
            ->where('center_id', $center->id)
            ->notCanceled()
            ->scheduledOn($today->toDateString())
            ->orderBy('scheduled_started_at')
            ->orderBy('id')
            ->get();

        $availabilities = Availability::query()
            ->with('trainer')
            ->where('center_id', $center->id)
            ->where('day', Weekday::of($today))
            ->openWithin($today, $today)
            ->whereIn('trainer_id', Trainer::query()->whereActiveIn($center->id)->select('id'))
            ->orderBy('start_time')
            ->get()
            ->filter(fn (Availability $availability) => $availability->occursOn($today));

        $trainers = $availabilities->pluck('trainer_id')
            ->merge($lessons->pluck('trainer_id'))
            ->unique()
            ->map(function (int $trainerId) use ($availabilities, $lessons, $today) {
                $workHours = $availabilities->where('trainer_id', $trainerId)->values();
                $trainerLessons = $lessons->where('trainer_id', $trainerId)->values();
                $trainer = $workHours->isNotEmpty() ? $workHours->first()->trainer : $trainerLessons->first()->trainer;

                return [
                    'trainer_id' => $trainerId,
                    'name' => $trainer->name,
                    'work_hours' => $workHours->map(fn (Availability $availability) => [
                        'start_time' => $availability->start_time,
                        'end_time' => $availability->end_time,
                    ])->all(),
                    'lessons' => $trainerLessons->map(fn (Lesson $lesson) => [
                        'id' => $lesson->id,
                        'start_time' => Carbon::parse($lesson->scheduled_started_at)->format('H:i'),
                        'end_time' => Carbon::parse($lesson->scheduled_ended_at)->isSameDay($today) ? Carbon::parse($lesson->scheduled_ended_at)->format('H:i') : '24:00',
                        'is_completed' => $lesson->status === LessonStatus::COMPLETED ? 1 : 0,
                    ])->all(),
                ];
            })
            ->sortBy([
                fn (array $a, array $b) => $this->getFirstStartTime($a) <=> $this->getFirstStartTime($b),
                fn (array $a, array $b) => $a['trainer_id'] <=> $b['trainer_id'],
            ])
            ->values();

        return $this->success([
            'trainer_count' => CenterTrainer::query()->where('center_id', $center->id)->count(),
            'lesson_count' => $lessons->count(),
            'completed_count' => $lessons->where('status', LessonStatus::COMPLETED)->count(),
            'trainers' => $trainers,
        ]);
    }

    private function getFirstStartTime(array $column): string
    {
        return collect($column['work_hours'])->merge($column['lessons'])->pluck('start_time')->min();
    }

    public function lessonJournals(DashboardRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $journals = LessonJournal::query()
            ->with(['lesson.trainer', 'lesson.centerUser', ...LessonJournal::getExerciseRelations()])
            ->whereNotNull('written_at')
            ->whereHas('lesson', fn (Builder $lessonQuery) => $lessonQuery->where('center_id', $center->id))
            ->latest('written_at')
            ->latest('id')
            ->paginate($request->per_page ?? 10);

        return LessonJournalResource::collection($journals);
    }
}
