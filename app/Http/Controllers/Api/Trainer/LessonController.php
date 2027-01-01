<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\LessonStatus;
use App\Enums\MessageType;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\LessonRequest;
use App\Http\Resources\LessonResource;
use App\Models\Center;
use App\Models\Conversation;
use App\Models\Lesson;
use App\Models\Routine;
use App\Models\RoutineExercise;
use App\Models\Trainer;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/*
 * 트레이너 수업: 전체 일정(날짜, 상태 칩), 회원별 PT 내역, 수업 상세(수업 진행 중, 일지 작성, 수정, 확인이 같이 쓴다),
 * 수업 루틴 선택의 수업 시작, 수업 진행 중의 메모, 일시정지와 다시 시작, 수업종료확정의 수업 종료. 내 수업 가운데 지금 센터 수업만 다룬다.
 * 수업 시간은 서버가 멈춘 시간을 빼고 센다 (Lesson::getElapsedSeconds, 정해야할것 확정된 것 08-D)
 */
class LessonController extends ApiController
{
    /** 날짜를 주면 그날 수업을 시간순으로, 없으면 최근 수업부터. 취소한 수업은 늘 뺀다.
     * 날짜를 주면 상태 칩과 상관없이 그날 수업 수를 counts 로 같이 준다 (건수 요약의 총, 완료, 예정. 예정은 진행 중 수업을 같이 센다)
     */
    public function index(LessonRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();
        // 회원별 PT 내역은 담당 회원만 본다 (00 공통 규칙 담당 회원 확인)
        $centerUser = $request->filled('center_user_id') ? $this->getManagedCenterUserOrFail((int) $request->center_user_id) : null;
        $direction = $request->filled('date') ? 'asc' : 'desc';

        $dayQuery = fn () => Lesson::query()
            ->where('trainer_id', auth()->id())
            ->where('center_id', $center->id)
            ->notCanceled()
            ->when($centerUser, fn (Builder $query) => $query->where('center_user_id', $centerUser->id))
            ->when($request->filled('date'), fn (Builder $query) => $query->scheduledOn($request->date));

        // 일정 행의 부위, 체크 표시(작성일), PT 내역의 총 볼륨
        $lessons = $dayQuery()
            ->with(['centerUser', 'journal' => fn ($query) => $query->withCount('drafts'), 'journal.sets'])
            ->when($request->filled('status'), fn (Builder $query) => $query->whereStatusChip($request->status))
            ->orderBy('scheduled_started_at', $direction)
            ->orderBy('id', $direction)
            ->paginate($request->per_page ?? 10);

        $resource = LessonResource::collection($lessons);
        $additional = [];

        if ($request->filled('date')) {
            $statuses = $dayQuery()->pluck('status');

            $additional['counts'] = [
                'total' => $statuses->count(),
                'completed' => $statuses->filter(fn (string $status) => $status === LessonStatus::COMPLETED)->count(),
                'scheduled' => $statuses->filter(fn (string $status) => in_array($status, Lesson::UNFINISHED_STATUSES, true))->count(),
            ];
        }

        // 끝났는데 회원에게 일지를 보내지 않은 수업의 날짜별 건수. 저장, 임시저장만 한 것도 센다
        if ($request->filled('unsent_from') && $request->filled('unsent_to')) {
            $additional['unsent'] = Lesson::query()
                ->where('trainer_id', auth()->id())
                ->where('center_id', $center->id)
                ->where('status', LessonStatus::COMPLETED)
                ->whereBetween('scheduled_started_at', ["{$request->unsent_from} 00:00:00", "{$request->unsent_to} 23:59:59"])
                ->whereDoesntHave('journal', fn (Builder $query) => $query->whereNotNull('written_at'))
                ->pluck('scheduled_started_at')
                ->countBy(fn ($at) => substr((string) $at, 0, 10));
        }

        return $resource->additional($additional);
    }

    /** 수업 상세: 회원, 이용권, 수업 루틴(운동, 세트), 일지 운동 행과 기록한 세트, 지금 세트, 임시저장 수
     */
    public function show(Lesson $lesson)
    {
        $this->checkTrainerLessonOrFail($lesson);

        return $this->success(LessonResource::make($lesson->loadTrainerDetail()));
    }

    /** 회원 루틴으로 수업 시작. 오늘 예정 수업만 시작하고 트레이너마다 진행 중 수업은 하나다 (정해야할것 08-C).
     * 수업일지가 생기고 고른 루틴의 구성 운동이 순서대로 운동 행으로 옮겨진다. 부위는 루틴 값을 옮겨 둔다 (루틴을 나중에 고쳐도 지난 수업 부위가 남는다)
     */
    public function start(LessonRequest $request, Lesson $lesson)
    {
        $result = DB::transaction(function () use ($request, $lesson) {
            // 같은 트레이너의 다른 수업 시작과 줄을 세운다 (진행 중 수업은 하나다). 지금 센터는 트레이너 행을 잡은 뒤에 본다
            $trainer = Trainer::query()->lockForUpdate()->findOrFail(auth()->id());
            $center = $trainer->getCurrentCenter();

            if (!$center) {
                return Center::NOT_SELECTED_MESSAGE;
            }

            /*
             * 잠그는 순서는 트레이너, 루틴, 수업이다 (00 공통 규칙. 루틴 수정이 루틴 행을 잡은 뒤 진행 중 수업을 잡는다). 확인은 수업부터 한다.
             * 루틴 행을 잡은 뒤 구성 운동을 잠그는 조회로 읽는다. 트레이너 루틴 수정이 루틴 행을 잡고 구성 운동을 지우므로,
             * 잠그지 않는 조회는 MySQL REPEATABLE READ 에서 트랜잭션 처음 스냅샷을 읽어 지워진 운동을 옮기다 외래 키 오류가 난다
             */
            $routine = Routine::query()->lockForUpdate()->find($request->routine_id);

            // 같은 수업의 시작이 두 번 들어오면 수업 행 잠금으로 줄을 서서 두 번째는 상태 확인에서 막힌다 (lesson_journals.lesson_id unique 가 마지막으로 막는다)
            $lesson = Lesson::query()->lockForUpdate()->findOrFail($lesson->id);

            if ($lesson->trainer_id !== $trainer->id || $lesson->center_id !== $center->id) {
                return Lesson::NOT_MY_LESSON_MESSAGE;
            }

            if ($lesson->status !== LessonStatus::SCHEDULED) {
                return '예정된 수업만 시작할 수 있습니다.';
            }

            // 예약 시간이 끝난 수업은 지난 수업 기록에서 진행을 확인하고 일지를 쓴다 (Figma 수정본 수업 시작 시도 · 예약 시간이 지난 경우 1005:22271)
            if ($lesson->isStartMissed()) {
                return Lesson::START_MISSED_MESSAGE;
            }

            if (!Carbon::parse($lesson->scheduled_started_at)->isToday()) {
                return '오늘 수업만 시작할 수 있습니다.';
            }

            if (!$routine || $routine->center_user_id !== $lesson->center_user_id || $routine->trainer_id !== $trainer->id) {
                return '이 회원의 루틴이 아닙니다.';
            }

            if ($routine->is_draft) {
                return '저장한 루틴으로만 시작할 수 있습니다.';
            }

            $routineExercises = $routine->routineExercises()->ordered()->sharedLock()->get();

            if ($routineExercises->isEmpty()) {
                return '운동이 없는 루틴으로는 시작할 수 없습니다.';
            }

            $inProgressLesson = Lesson::findInProgressOf($trainer->id);

            if ($inProgressLesson !== null) {
                return $inProgressLesson->getInProgressExistsMessageFor($lesson);
            }

            // 관리자가 진행 중 수업을 예정으로 되돌려 지난 시작의 일지가 남은 경우. 일지를 지우는 것은 관리자 수업일지 삭제다
            if ($lesson->journal()->exists()) {
                return '이미 수업일지가 있는 수업입니다.';
            }

            // 관리자가 진행 중 수업을 예정으로 되돌리고 일지를 지운 뒤 다시 시작하면 지난 시작의 멈춘 시간을 비운다
            $lesson->update([
                'status' => LessonStatus::IN_PROGRESS,
                'started_at' => now()->format('Y-m-d H:i:s'),
                ...$lesson->getClearedPauseAttributes(),
            ]);

            $journal = $lesson->journal()->create([
                'routine_id' => $routine->id,
                'body_part' => $routine->body_part,
            ]);

            $routineExercises->values()->each(fn (RoutineExercise $routineExercise, int $index) => $journal->exercises()->create([
                'routine_exercise_id' => $routineExercise->id,
                'exercise_id' => $routineExercise->exercise_id,
                'order' => $index + 1,
            ]));

            return $lesson;
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(LessonResource::make($result->loadTrainerDetail()));
    }

    /** 수업 메모 저장. 진행 중 수업에만 쓴다. 저장 버튼이 없어 입력칸을 벗어날 때와 수업종료 모달을 열기 전에 부른다
     */
    public function memo(LessonRequest $request, Lesson $lesson)
    {
        $this->checkTrainerLessonOrFail($lesson);

        // 수업 종료와 겹쳐도 진행 중일 때만 바뀌게 상태를 조건으로 건다
        $updatedCount = Lesson::query()
            ->whereKey($lesson->id)
            ->where('status', LessonStatus::IN_PROGRESS)
            ->update(['memo' => $request->memo]);

        if ($updatedCount === 0) {
            return $this->failed(Lesson::NOT_IN_PROGRESS_MESSAGE);
        }

        return $this->success(LessonResource::make($lesson->refresh()->loadTrainerDetail()));
    }

    /** 일시정지. 수업 시간이 멈춘다 (수업 진행 중의 [일시정지])
     */
    public function pause(Lesson $lesson)
    {
        return $this->updateInProgressLesson($lesson, function (Lesson $lockedLesson) {
            if ($lockedLesson->paused_at !== null) {
                return '이미 멈춘 수업입니다.';
            }

            $lockedLesson->pause();

            return null;
        });
    }

    /** 다시 시작. 멈춘 시간을 빼고 수업 시간을 이어 센다 ([계속하기])
     */
    public function resume(Lesson $lesson)
    {
        return $this->updateInProgressLesson($lesson, function (Lesson $lockedLesson) {
            if ($lockedLesson->paused_at === null) {
                return '멈추지 않은 수업입니다.';
            }

            $lockedLesson->resume();

            return null;
        });
    }

    /** 수업 종료. 끝내지 않은 세트는 기록 없이 남는다. 같은 트랜잭션에서 회원과의 대화에 PT 수업 종료 카드(LESSON_ENDED)가 들어가고 회원에게 수업 종료 알림이 간다 (12)
     */
    public function end(Lesson $lesson)
    {
        $this->checkTrainerLessonOrFail($lesson);

        $result = DB::transaction(function () use ($lesson) {
            /*
             * 잠그는 순서는 트레이너, 명부 행, 수업, 센터다 (00 공통 규칙, Lesson::lockForLessonNotice).
             * 두 번 눌러도 한 번만 끝나게 수업 행을 잡고 진행 중일 때만 끝낸다. 잡은 채로 부르는 sendLessonNotice 가 같은 수업의 수업 종료 카드를 한 번만 만든다
             */
            $lesson = Lesson::lockForLessonNotice($lesson);

            if ($lesson->status !== LessonStatus::IN_PROGRESS) {
                return Lesson::NOT_IN_PROGRESS_MESSAGE;
            }

            // 멈춘 중이면 멈춘 시간을 먼저 더해서, 끝난 수업은 paused_at 이 늘 비어 있다
            $lesson->resume();
            $lesson->update([
                'status' => LessonStatus::COMPLETED,
                'ended_at' => now()->format('Y-m-d H:i:s'),
            ]);

            // 앱과 이어지지 않은 회원은 받을 사람이 없어 만들지 않고, 관리자가 진행 중으로 되돌린 수업은 이미 보낸 카드가 있어 다시 만들지 않는다. 탈퇴한 회원에게는 만든다 (정해야할것 08-H)
            Conversation::sendLessonNotice($lesson, MessageType::LESSON_ENDED);

            return $lesson;
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(LessonResource::make($result->loadTrainerDetail()));
    }

    /*
     * 내 진행 중 수업을 바꾸고 바뀐 수업 상세를 돌려준다. update 는 행 잠금으로 다시 읽은 수업을 받아 바꾸고, 바꿀 수 없으면 거절 문구를 돌려준다.
     * 두 기기에서 같이 눌러도 멈춘 시간이 두 번 더해지지 않게, 세트 완료, 수업 종료와 같은 수업 행 잠금으로 줄을 세운다
     */
    private function updateInProgressLesson(Lesson $lesson, callable $update)
    {
        $this->checkTrainerLessonOrFail($lesson);

        $rejectedMessage = DB::transaction(function () use ($lesson, $update) {
            $lockedLesson = Lesson::query()->lockForUpdate()->findOrFail($lesson->id);

            if ($lockedLesson->status !== LessonStatus::IN_PROGRESS) {
                return Lesson::NOT_IN_PROGRESS_MESSAGE;
            }

            return $update($lockedLesson);
        });

        if ($rejectedMessage !== null) {
            return $this->failed($rejectedMessage);
        }

        return $this->success(LessonResource::make($lesson->refresh()->loadTrainerDetail()));
    }
}
