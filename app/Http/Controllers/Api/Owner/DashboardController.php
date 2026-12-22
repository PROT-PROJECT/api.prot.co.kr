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

/*
 * 대표 웹 대시보드에서 다른 묶음 API 로 받을 수 없는 값 (03): KPI 카드 4개, 트레이너 일일 PT 시간표, 방금 작성된 수업 일지. 오늘의 트레이너별 일정 API 는 Figma 수정본에서 카드가 숨겨져 12-05 에 지웠다.
 * 문의 카드는 14, 상담 카드는 05 API 를 쓴다. 지금 센터(내 지점)의 값만 센다
 */
class DashboardController extends ApiController
{
    /** KPI 카드 4개와 지난달 대비 (정해야할것 03-A). 기간을 보내지 않으면 이번달 1일 ~ 오늘이다 (10 결제 숫자 카드와 같다).
     * 지난달 대비는 시작일과 끝일을 각각 한 달 앞으로 옮긴 비교 기간(3월 31일 → 2월 28일)과 견준다. 비교 날은 비교 기간의 끝일이다.
     * 앱 이용중 회원과 응답 대기는 끝날 23:59:59 시각의 수와 비교 날 같은 시각의 수의 차, PT 등록과 일일 출석은 증감률이다 (비교 값이 0 이면 null).
     * 화면 문구, 부호, % 는 프론트가 붙인다
     */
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
        // 문의만 센다. 상담 신청(05)의 대기 건은 넣지 않는다 (정해야할것 14-D)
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

    /** 트레이너 일일 PT 시간표 (Figma 수정본 대시보드 860:7697, 12-04). 지금 센터에서 오늘 근무하거나 수업(취소 제외)이 있는 트레이너마다 한 열이다.
     * 근무 구간은 활동중(ACTIVE) 소속 트레이너의 가능시간 가운데 오늘 열리는 것이다. 수업은 휴직, 퇴사, 탈퇴한 트레이너의 것도 나온다.
     * 열 순서는 첫 근무나 수업 시작이 이른 트레이너부터, 같으면 trainer_id 순이다. 다음 날로 넘어가는 수업의 끝은 그날 '24:00' 이다.
     * trainer_count 는 소속 트레이너 수(상태와 상관없이, 왼쪽 메뉴 트레이너 관리 수와 같다), lesson_count 는 오늘 수업 수, completed_count 는 그 가운데 완료 수다
     */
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

    // 시간표 열의 첫 근무나 수업 시작 'HH:MM'
    private function getFirstStartTime(array $column): string
    {
        return collect($column['work_hours'])->merge($column['lessons'])->pluck('start_time')->min();
    }

    /** 방금 작성된 수업 일지: 지금 센터 수업의 작성완료한 일지, 최근 작성부터. 시작만 한 일지와 임시저장은 나오지 않는다.
     * 수정완료로 작성일(written_at)이 바뀌지 않아 고친 일지가 위로 올라오지 않는다 (정해야할것 08-E).
     * 칩의 부위(하체)는 body_part, 운동(스쿼트)은 운동 기록 첫 행(exercises 순서대로)의 운동 이름이다 (정해야할것 03-D).
     * 탈퇴한 트레이너, 명부에서 지운 회원, 관리자가 지운 운동도 이름이 보인다 (관계가 withTrashed 다)
     */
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
