<?php

namespace App\Http\Controllers\Api;

use App\Enums\WorkoutStatus;
use App\Http\Requests\WorkoutRequest;
use App\Http\Resources\TodayWorkoutResource;
use App\Http\Resources\WorkoutResource;
use App\Models\CenterUser;
use App\Models\Routine;
use App\Models\RoutineSet;
use App\Models\Workout;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/*
 * 회원 운동 (운동 시작, 루틴 시작, 운동 진행 상황, 일시정지, 다시 시작, 운동 종료, 운동 기록 저장).
 * 회원이 운동을 끝내면(운동 기록 저장, 운동 종료, 루틴의 마지막 세트) 끝낸 시각이 그날 출석의 퇴장으로 남고, 퇴장 뒤 30분 안에 운동을 다시 시작하면 그 방문을 이어간다 (CenterUser::checkOutAfterWorkout, resumeTodayCheckIn, 사용자 결정 12-15).
 * Figma 수정본(12-04)부터 홈 [운동 시작]은 루틴 없이 운동 시간을 재기 시작하고(나의 운동 860:17069), [운동 종료]는 운동 기록(860:17030)에서 운동 부위, 유형을 고른 뒤 끝낸다.
 * 운동 시간은 서버가 멈춘 시간을 빼고 센다(Workout::getElapsedSeconds). 휴식 시간은 기기 안에서 센다 (정해야할것 09-G)
 */
class WorkoutController extends ApiController
{
    /** 운동 시작과 루틴 시작.
     * 루틴을 비우면(홈 [운동 시작]) 오늘 진행 중인 운동이 있으면 그 운동을, 없으면 루틴 없는 운동을 새로 만들어 돌려준다.
     * 루틴을 주면 같은 날 시작해 끝내지 않은 같은 루틴 운동이 있으면 새로 만들지 않고 그 운동을 돌려준다.
     * 오늘 진행 중인 운동이 루틴 없이 시작한 운동이면 그 운동에 이 루틴을 붙여 이어 잰다 (나의 운동에서 루틴 시작).
     * 다른 루틴을 시작하면 오늘 진행 중인 운동을 [운동 종료] 처럼 끝내고(남은 세트는 기록 없이) 새 운동을 만든다. 진행 중인 운동이 둘 남지 않게 한다 (사용자 지시 11-24, 정해야할것 09-G)
     * 다른 날 끝내지 않고 둔 운동은 이어지지 않고 끝내지도 않는다. 지금 끝내면 운동 시간이 날을 넘겨 늘어난다
     * 오늘 출석이 퇴장한 지 30분 안이면 퇴장을 지워 그 방문을 이어간다 (CenterUser::resumeTodayCheckIn). 다른 루틴을 시작해 끝낸 운동은 퇴장을 남기지 않는다
     */
    public function store(WorkoutRequest $request)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();
        $routine = null;

        if ($request->filled('routine_id')) {
            // 다른 회원의 루틴, 임시저장한 루틴, 관리자가 지운 루틴은 시작할 수 없다
            $routine = Routine::query()
                ->where('center_user_id', $centerUser->id)
                ->saved()
                ->find($request->routine_id);

            if (!$routine) {
                return $this->failed('본인 루틴만 시작할 수 있습니다.');
            }

            if (!RoutineSet::query()->ofRoutine($routine->id)->exists()) {
                return $this->failed('운동이 없는 루틴입니다.');
            }
        }

        $workout = DB::transaction(function () use ($centerUser, $routine) {
            // 시작이 동시에 두 번 들어와도 운동이 하나만 생기게 명부 행을 잡고 이어서 할 운동을 찾는다
            CenterUser::query()->whereKey($centerUser->id)->lockForUpdate()->first();

            $centerUser->resumeTodayCheckIn();

            // 오늘 진행 중인 운동. 세트 완료, 일시정지와 줄을 서게 운동 행을 잡는다
            $inProgressWorkout = Workout::query()
                ->latestInProgressToday($centerUser)
                ->lockForUpdate()
                ->first();

            if ($inProgressWorkout && ($routine === null || (int) $inProgressWorkout->routine_id === $routine->id)) {
                return $inProgressWorkout;
            }

            if ($inProgressWorkout && $inProgressWorkout->routine_id === null) {
                $inProgressWorkout->update(['routine_id' => $routine->id]);

                return $inProgressWorkout;
            }

            // 다른 루틴의 오늘 진행 중인 운동을 끝낸다. 같은 운동의 세트 완료, 일시정지와 줄을 서게 운동 행을 잡는다
            Workout::query()
                ->latestInProgressToday($centerUser)
                ->lockForUpdate()
                ->get()
                ->each(fn (Workout $otherWorkout) => $otherWorkout->end());

            return Workout::query()->create([
                'center_id' => $centerUser->center_id,
                'center_user_id' => $centerUser->id,
                'routine_id' => $routine?->id,
                'started_at' => now()->format('Y-m-d H:i:s'),
                'ended_at' => null,
            ]);
        });

        return $this->success(WorkoutResource::make($workout->loadProgress()));
    }

    /** 회원 홈 운동 카드의 오늘 운동 상태 (WorkoutStatus: 운동 전, 운동 중, 운동 완료. Workout::getTodayStatus).
     * 운동 중이면 운동 타이머 카드와 나의 운동(시작 시각, 운동 시간, 일시정지, 루틴)을 그릴 진행 중 운동(workout)을 같이 준다. 운동 중이 아니면 null 이다
     * 운동 완료면 [기록 보기] 가 갈 오늘 마지막에 끝낸 운동 id(ended_workout_id)와 그 루틴(ended_workout_routine_id, 루틴 없이 한 운동은 null)을 준다. 운동 완료가 아니면 null 이다 (사용자 지시 11-24)
     * 지금 센터에 오늘 출석이 있는지(is_checked_in, 1 또는 0)도 준다. 회원앱 비콘 체크인이 운동 중이고 오늘 출석이 없을 때만 비콘을 찾는다 (AppBeaconCheckIn, 사용자 지시 12-15)
     * 지금 센터 명부 행이 없으면 실패가 아니라 운동 전이다. 홈에 들어올 때마다 부르는 뱃지라 실패하면 홈마다 같은 알림이 한 번 더 뜬다 (홈 메시지 아이콘의 점과 같다)
     */
    public function today()
    {
        $centerUser = $this->findCurrentCenterUser();

        if ($centerUser === null) {
            return $this->success(['status' => WorkoutStatus::BEFORE, 'workout' => null, 'ended_workout_id' => null, 'ended_workout_routine_id' => null, 'ended_workout_has_types' => null, 'ended_workouts' => [], 'is_checked_in' => 0]);
        }

        $todayInProgressWorkout = Workout::findTodayInProgress($centerUser);
        $todayEndedWorkout = $todayInProgressWorkout === null ? Workout::findTodayLastEnded($centerUser) : null;

        return $this->success([
            'status' => Workout::getTodayStatus($todayInProgressWorkout, $todayEndedWorkout),
            'workout' => $todayInProgressWorkout === null ? null : TodayWorkoutResource::make($todayInProgressWorkout),
            'ended_workout_id' => $todayEndedWorkout?->id,
            // 운동 완료의 [기록 보기] 가 갈 곳: 루틴 없이 한 운동(null)은 운동 기록, 루틴으로 한 운동은 그 루틴 진행 기록이다
            'ended_workout_routine_id' => $todayEndedWorkout?->routine_id,
            // 운동 기록에서 운동 부위, 유형을 저장했는지. 루틴 운동을 저장하지 않고 나왔으면 [기록 보기] 가 운동 기록으로 가서 다시 남긴다 (체크인 최근 출석의 부위 칩)
            'ended_workout_has_types' => $todayEndedWorkout === null ? null : (int) ($todayEndedWorkout->types !== null),
            'ended_workouts' => Workout::getTodayEnded($centerUser)->map(fn (Workout $workout) => [
                'id' => $workout->id,
                'routine_id' => $workout->routine_id,
                'has_types' => (int) ($workout->types !== null),
                'started_at' => $workout->started_at,
            ]),
            // 자정을 넘겨 운동 중이면 시작한 날의 출석으로 본다. 앱이 같은 방문을 새 출석으로 또 남기지 않게 한다
            'is_checked_in' => (int) ($centerUser->hasCheckedInToday() || ($todayInProgressWorkout !== null
                && $centerUser->checkIns()->where('checked_in_on', Carbon::parse($todayInProgressWorkout->started_at)->toDateString())->exists())),
        ]);
    }

    /** 운동 진행 상황: 루틴(운동, 세트), 완료한 세트, 지금 세트
     */
    public function show(Workout $workout)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        if ($workout->center_user_id !== $centerUser->id) {
            return $this->failed('본인 운동 기록만 볼 수 있습니다.');
        }

        return $this->success(WorkoutResource::make($workout->loadProgress()));
    }

    // 일시정지. 운동 시간이 멈춘다 (홈 운동 카드와 루틴 진행의 [일시정지])
    public function pause(Workout $workout)
    {
        return $this->updateInProgressWorkout($workout, function (Workout $lockedWorkout) {
            if ($lockedWorkout->paused_at !== null) {
                return '이미 멈춘 운동입니다.';
            }

            $lockedWorkout->pause();

            return null;
        });
    }

    // 다시 시작. 멈춘 시간을 빼고 운동 시간을 이어 센다 ([계속하기])
    public function resume(Workout $workout)
    {
        return $this->updateInProgressWorkout($workout, function (Workout $lockedWorkout) {
            if ($lockedWorkout->paused_at === null) {
                return '멈추지 않은 운동입니다.';
            }

            $lockedWorkout->resume();

            return null;
        });
    }

    // 운동 종료. 남은 세트는 기록 없이 두고 운동을 끝내고, 끝낸 시각을 출석의 퇴장으로 남긴다. Figma 수정본(12-04) 화면은 부르지 않고 운동 기록 저장(record)이 끝낸다
    public function end(Workout $workout)
    {
        return $this->updateInProgressWorkout(
            $workout,
            function (Workout $lockedWorkout) {
                $lockedWorkout->end();

                return null;
            },
            fn (CenterUser $centerUser, Workout $endedWorkout) => $centerUser->checkOutAfterWorkout($endedWorkout),
        );
    }

    /** 운동 기록 저장 (Figma 수정본 운동 기록 860:17030 [운동 기록 저장]). 진행 중인 운동이면 끝내고, 고른 운동 부위, 유형을 남긴다.
     * 루틴의 마지막 세트로 이미 끝난 운동도 부위, 유형을 남기고, 다시 저장하면 바뀐다. 이 저장으로 운동을 끝냈으면 끝낸 시각을 출석의 퇴장으로 남긴다
     */
    public function record(WorkoutRequest $request, Workout $workout)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        if ($workout->center_user_id !== $centerUser->id) {
            return $this->failed('본인 운동만 바꿀 수 있습니다.');
        }

        $hasEnded = DB::transaction(fn () => Workout::query()->lockForUpdate()->findOrFail($workout->id)->record($request->validated()['types']));

        $workout->refresh();

        // 운동 행 잠금을 푼 뒤 명부 행을 잡는다 (CenterUser::checkOutAfterWorkout)
        if ($hasEnded) {
            $centerUser->checkOutAfterWorkout($workout);
        }

        return $this->success(WorkoutResource::make($workout->loadProgress()));
    }

    /*
     * 내 진행 중 운동을 바꾸고 바뀐 운동 진행 상황을 돌려준다. update 는 행 잠금으로 다시 읽은 운동을 받아 바꾸고, 바꿀 수 없으면 거절 문구를 돌려준다.
     * 두 기기에서 같이 눌러도 멈춘 시간이 두 번 더해지지 않게, 세트 완료와 같은 운동 행 잠금으로 줄을 세운다.
     * afterUpdate 는 바꾼 뒤 운동 행 잠금을 푼 다음 명부 행과 바뀐 운동을 받는다 (운동 종료의 퇴장)
     */
    private function updateInProgressWorkout(Workout $workout, callable $update, ?callable $afterUpdate = null)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        if ($workout->center_user_id !== $centerUser->id) {
            return $this->failed('본인 운동만 바꿀 수 있습니다.');
        }

        $rejectedMessage = DB::transaction(function () use ($workout, $update) {
            $lockedWorkout = Workout::query()->lockForUpdate()->findOrFail($workout->id);

            if ($lockedWorkout->ended_at !== null) {
                return '이미 끝난 운동입니다.';
            }

            return $update($lockedWorkout);
        });

        if ($rejectedMessage !== null) {
            return $this->failed($rejectedMessage);
        }

        $workout->refresh();

        if ($afterUpdate !== null) {
            $afterUpdate($centerUser, $workout);
        }

        return $this->success(WorkoutResource::make($workout->loadProgress()));
    }
}
