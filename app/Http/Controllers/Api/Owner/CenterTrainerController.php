<?php

namespace App\Http\Controllers\Api\Owner;

use App\Models\Lesson;
use App\Models\Availability;
use App\Enums\Weekday;
use App\Enums\LessonStatus;
use App\Enums\LessonSatisfaction;
use App\Enums\CenterTrainerStatus;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\CenterTrainerRequest;
use App\Http\Resources\CenterTrainerResource;
use App\Models\CenterTrainer;
use App\Models\Trainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/*
 * 대표 웹 트레이너 관리: 숫자 카드와 상태 탭 인원, 트레이너 표, 정보 수정 모달(이름, 상태), 삭제.
 * 소속은 트레이너가 코드나 검색으로 더해 등록이 없다 (02). 퇴사, 삭제 뒤에는 트레이너의 지금 센터를 다시 정한다 (정해야할것 11-K)
 */
class CenterTrainerController extends ApiController
{
    const NOT_MY_CENTER_TRAINER_MESSAGE = '자기 센터 트레이너만 관리할 수 있습니다.';

    const ERASED_TRAINER_NAME_MESSAGE = '탈퇴하고 7일이 지난 트레이너의 이름은 바꿀 수 없습니다.';

    const RESIGNED_TRAINER_NAME_MESSAGE = '퇴사한 트레이너의 이름은 바꿀 수 없습니다.';

    const REACTIVATED_TRAINER_NAME_MESSAGE = '퇴사한 적이 있는 트레이너의 이름은 바꿀 수 없습니다.';

    /** 전체 트레이너 카드와 상태 탭 인원. 소속 상태와 상관없이 지금 센터의 소속 행을 센다
     */
    public function summary()
    {
        $center = $this->getCurrentCenterOrFail();
        $centerTrainerQuery = fn () => CenterTrainer::query()->where('center_id', $center->id);

        return $this->success([
            'total_count' => $centerTrainerQuery()->count(),
            'joined_this_month_count' => $centerTrainerQuery()->whereBetween('joined_on', [today()->startOfMonth()->toDateString(), today()->toDateString()])->count(),
            'status_counts' => collect(CenterTrainerStatus::getValues())
                ->mapWithKeys(fn (string $status) => [$status => $centerTrainerQuery()->where('status', $status)->count()]),
        ]);
    }

    /** 트레이너 표. 상태 탭, 이름 검색, 입사일 최근순. 회원 모달의 담당 트레이너 목록도 status ACTIVE 로 부른다.
     * 관리자가 탈퇴 처리한 트레이너는 소속 행이 남아 trainer.deleted_at 으로 구분한다
     */
    public function index(CenterTrainerRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $centerTrainers = CenterTrainer::query()
            ->with('trainer')
            ->withBoardValues()
            ->where('center_id', $center->id)
            ->when($request->filled('status'), fn (Builder $statusQuery) => $statusQuery->where('status', $request->status))
            ->when($request->filled('word'), fn (Builder $wordQuery) => $wordQuery
                ->whereHas('trainer', fn (Builder $trainerQuery) => $trainerQuery->where('name', 'like', '%' . $request->word . '%')))
            ->orderByDesc('joined_on')
            ->orderByDesc('id')
            ->paginate($request->per_page ?? 10);

        return CenterTrainerResource::collection($centerTrainers);
    }

    /** 트레이너 상세 패널: 프로필(전문 분야, 경력)과 오늘 근무 시간, PT 수. 근무 시간은 대시보드 시간표처럼 오늘 열어 둔 가능시간이다
     */
    public function show(CenterTrainer $centerTrainer)
    {
        if (!$this->isMyCenterTrainer($centerTrainer)) {
            return $this->failed(self::NOT_MY_CENTER_TRAINER_MESSAGE);
        }

        $today = today();
        $profile = $centerTrainer->trainer->trainerProfile;

        $workHours = Availability::query()
            ->where('center_id', $centerTrainer->center_id)
            ->where('trainer_id', $centerTrainer->trainer_id)
            ->where('day', Weekday::of($today))
            ->openWithin($today, $today)
            ->orderBy('start_time')
            ->get()
            ->filter(fn (Availability $availability) => $availability->occursOn($today))
            ->map(fn (Availability $availability) => ['start_time' => $availability->start_time, 'end_time' => $availability->end_time])
            ->values();

        $lessons = Lesson::query()
            ->where('center_id', $centerTrainer->center_id)
            ->where('trainer_id', $centerTrainer->trainer_id)
            ->notCanceled()
            ->scheduledOn($today->toDateString())
            ->get(['id', 'status']);
        $completedCount = $lessons->where('status', LessonStatus::COMPLETED)->count();

        return $this->success([
            'specialties' => $profile?->specialties ?? [],
            'career_years' => $profile?->getCareerYears(),
            'work_hours' => $workHours,
            'completed_count' => $completedCount,
            'scheduled_count' => $lessons->count() - $completedCount,
        ]);
    }

    // 대표 전용 의견함: 그 트레이너가 지금 센터에서 한 수업의 응답. 회원 이름은 주지 않는다
    public function satisfactionResponses(CenterTrainer $centerTrainer)
    {
        $center = $this->getCurrentCenterOrFail();

        if ($centerTrainer->center_id !== $center->id) {
            return $this->failed('지금 센터의 트레이너만 볼 수 있습니다.');
        }

        return $this->success(Lesson::query()
            ->where('center_id', $center->id)
            ->where('trainer_id', $centerTrainer->trainer_id)
            ->where('status', LessonStatus::COMPLETED)
            ->whereNotNull('satisfaction')
            ->orderByDesc('scheduled_started_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Lesson $lesson) => [
                'id' => $lesson->id,
                'scheduled_started_at' => $lesson->scheduled_started_at,
                'satisfaction' => $lesson->satisfaction,
                'opinion' => $lesson->satisfaction_opinion,
            ]));
    }

    /** 트레이너별 수업 만족도 (대표만). 회원은 트레이너마다 마지막 응답으로 한 번만 센다. 누가 남겼는지는 내보내지 않는다.
     * 퇴사한 트레이너는 응답이 있을 때만 넣는다
     */
    public function satisfaction()
    {
        $center = $this->getCurrentCenterOrFail();

        $lessonsByTrainer = Lesson::query()
            ->where('center_id', $center->id)
            ->where('status', LessonStatus::COMPLETED)
            ->whereNotNull('satisfaction')
            ->orderByDesc('satisfaction_responded_at')
            ->orderByDesc('id')
            ->get(['id', 'trainer_id', 'center_user_id', 'satisfaction', 'satisfaction_opinion'])
            ->groupBy('trainer_id');

        $trainers = CenterTrainer::query()
            ->with('trainer')
            ->where('center_id', $center->id)
            ->get()
            ->filter(fn (CenterTrainer $centerTrainer) => $centerTrainer->status !== CenterTrainerStatus::RESIGNED || $lessonsByTrainer->has($centerTrainer->trainer_id))
            ->map(function (CenterTrainer $centerTrainer) use ($lessonsByTrainer) {
                $lessons = $lessonsByTrainer->get($centerTrainer->trainer_id, collect());
                $latest = $lessons->unique('center_user_id');

                return [
                    'id' => $centerTrainer->id,
                    'name' => $centerTrainer->trainer->name,
                    'satisfied_count' => $latest->where('satisfaction', LessonSatisfaction::LIKE)->count(),
                    'dissatisfied_count' => $latest->where('satisfaction', LessonSatisfaction::DISLIKE)->count(),
                    'opinions' => $latest->pluck('satisfaction_opinion')->filter()->values(),
                ];
            })
            ->sortByDesc(fn (array $row) => [$row['satisfied_count'] + $row['dissatisfied_count'], $row['satisfied_count']])
            ->values();

        return $this->success([
            // 트레이너마다 센 회원 수의 합이라 두 트레이너에게 응답한 회원은 두 번 센다. 만족 + 불만족 = 응답한 회원
            'respondent_count' => $trainers->sum('satisfied_count') + $trainers->sum('dissatisfied_count'),
            'satisfied_count' => $trainers->sum('satisfied_count'),
            'dissatisfied_count' => $trainers->sum('dissatisfied_count'),
            'trainers' => $trainers,
        ]);
    }

    /** 정보 수정 모달: 트레이너 계정 이름과 이 센터 소속 상태. 이름은 다른 센터와 트레이너앱에서도 바뀐다 (정해야할것 11-J, 11-R).
     * 퇴사로 바꾸면 그 트레이너의 지금 센터를 다시 정한다
     */
    public function update(CenterTrainerRequest $request, CenterTrainer $centerTrainer)
    {
        if (!$this->isMyCenterTrainer($centerTrainer)) {
            return $this->failed(self::NOT_MY_CENTER_TRAINER_MESSAGE);
        }

        $result = DB::transaction(function () use ($request, $centerTrainer) {
            /*
             * 트레이너 근무 센터 추가, 삭제와 관리자 소속 수정, 예약 신청과 수락(트레이너 행을 잡고 신청, 수업을 만든다), 대표 PT 이용권 등록과 줄을 서게 계정 행을 잡는다.
             * 잡은 뒤 다시 읽은 소속과 수업, 신청으로 확인하고 다시 읽은 계정으로 지금 센터를 정한다
             */
            $trainer = Trainer::withTrashed()->lockForUpdate()->findOrFail($centerTrainer->trainer_id);
            $centerTrainer = CenterTrainer::query()->find($centerTrainer->id);

            if (!$centerTrainer) {
                return self::NOT_MY_CENTER_TRAINER_MESSAGE;
            }

            // 개인정보를 지운 계정에 이름을 다시 저장하지 않는다. 지우기 전에 열어둔 수정 모달은 예전 이름을 그대로 보낸다 (ErasesPersonalInfo)
            if ($trainer->isPersonalInfoErased() && $request->name !== $trainer->name) {
                return self::ERASED_TRAINER_NAME_MESSAGE;
            }

            // 이름은 계정 전체에서 바뀌어, 퇴사한 소속에서는 그대로 둔다
            if ($centerTrainer->status === CenterTrainerStatus::RESIGNED && $request->name !== $trainer->name) {
                return self::RESIGNED_TRAINER_NAME_MESSAGE;
            }

            if ($centerTrainer->reactivated_at !== null && $request->name !== $trainer->name) {
                return self::REACTIVATED_TRAINER_NAME_MESSAGE;
            }

            if ($centerTrainer->status === CenterTrainerStatus::RESIGNED && $request->status !== CenterTrainerStatus::RESIGNED && $centerTrainer->consent_withdrawn_at !== null) {
                return CenterTrainer::CONSENT_WITHDRAWN_MESSAGE;
            }

            $isResigning = $request->status === CenterTrainerStatus::RESIGNED && $centerTrainer->status !== CenterTrainerStatus::RESIGNED;
            $resignRejectedMessage = $isResigning ? $centerTrainer->getResignRejectedMessage() : null;

            if ($resignRejectedMessage) {
                return $resignRejectedMessage;
            }

            $trainer->update(['name' => $request->name]);
            // 입사일은 보낼 때만 고친다
            $centerTrainer->update(['status' => $request->status] + array_filter(['joined_on' => $request->joined_on]));
            CenterTrainer::reassignCurrentCenter($trainer);

            return $centerTrainer;
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(CenterTrainerResource::make($this->findBoardRow($result->id)));
    }

    /** 트레이너를 센터에서 삭제 (소속 행 삭제). 트레이너 계정, 지난 수업, 결제는 그대로다. 지금 센터가 이 센터였으면 다시 정한다
     */
    public function destroy(CenterTrainer $centerTrainer)
    {
        if (!$this->isMyCenterTrainer($centerTrainer)) {
            return $this->failed(self::NOT_MY_CENTER_TRAINER_MESSAGE);
        }

        $rejectedMessage = DB::transaction(function () use ($centerTrainer) {
            // 대표 PT 이용권 등록(트레이너 행을 공유 잠금으로 잡고 이용권을 만든다)과 예약 수락이 끝난 뒤의 이용권, 수업으로 확인하게 계정 행을 잡는다
            $trainer = Trainer::withTrashed()->lockForUpdate()->findOrFail($centerTrainer->trainer_id);
            $centerTrainer = CenterTrainer::query()->find($centerTrainer->id);

            if (!$centerTrainer) {
                return null;
            }

            if ($centerTrainer->hasUnfinishedTicket() || $centerTrainer->hasUnfinishedLesson()) {
                return '담당 회원의 PT 가 남아 있어 삭제할 수 없습니다.';
            }

            if ($centerTrainer->hasAwaitingBooking()) {
                return '대기 중인 예약 신청이 있어 삭제할 수 없습니다.';
            }

            $centerTrainer->delete();
            CenterTrainer::reassignCurrentCenter($trainer);

            return null;
        });

        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        return $this->success();
    }

    // 같은 대표의 다른 지점 소속도 지금 센터가 아니면 고치거나 지울 수 없다
    private function isMyCenterTrainer(CenterTrainer $centerTrainer): bool
    {
        return $centerTrainer->center_id === $this->getCurrentCenterOrFail()->id;
    }


    // 트레이너 표 한 행과 같은 값으로 다시 읽는다 (정보 수정 응답)
    private function findBoardRow(int $centerTrainerId): CenterTrainer
    {
        return CenterTrainer::query()->with('trainer')->withBoardValues()->findOrFail($centerTrainerId);
    }
}
