<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\LessonStatus;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\TrainerUserRequest;
use App\Http\Resources\LessonResource;
use App\Http\Resources\RoutineResource;
use App\Http\Resources\TrainerUserResource;
use App\Models\CenterTrainer;
use App\Models\CenterUser;
use App\Models\Lesson;
use App\Models\Routine;
use App\Models\TrainerUser;
use Illuminate\Http\Exceptions\HttpResponseException;

/*
 * 대표 웹 트레이너 관리의 회원 리스트 패널과 회원별 정보 패널 (요약, 코칭 메모, PT 내역, 작성된 루틴). 보기만 한다 (코칭 메모는 트레이너만 고친다, 정해야할것 11-G).
 * 지금 센터 소속 행의 트레이너와 지금 센터 명부 행의 연결만 본다. 퇴사했거나 탈퇴한 트레이너의 회원도 본다
 */
class TrainerUserController extends ApiController
{
    const NOT_TRAINER_USER_MESSAGE = '이 트레이너의 담당 회원이 아닙니다.';

    /** 회원 리스트: 트레이너앱 회원 목록과 같은 조회, 정렬, 칩 인원
     */
    public function index(TrainerUserRequest $request, CenterTrainer $centerTrainer)
    {
        $this->checkCenterTrainerOrFail($centerTrainer);

        return $this->getTrainerUserList($request, $centerTrainer->trainer_id, $centerTrainer->center_id);
    }

    /** 회원별 정보: 이름, 요약("11번째", "이용중"), 코칭 메모
     */
    public function show(CenterTrainer $centerTrainer, CenterUser $centerUser)
    {
        $this->checkCenterTrainerOrFail($centerTrainer);

        return $this->success(TrainerUserResource::make($this->getTrainerUserOrFail($centerTrainer, $centerUser)));
    }

    /** 회원별 PT 내역: 이 트레이너와 이 회원의 완료 수업, 최근 수업부터. 부위와 총 볼륨은 수업일지 값이다 (트레이너 회원별 PT 내역과 같다)
     */
    public function lessons(TrainerUserRequest $request, CenterTrainer $centerTrainer, CenterUser $centerUser)
    {
        $this->checkCenterTrainerOrFail($centerTrainer);
        $this->getTrainerUserOrFail($centerTrainer, $centerUser);

        $lessons = Lesson::query()
            ->with(['centerUser', 'journal.sets'])
            ->where('trainer_id', $centerTrainer->trainer_id)
            ->where('center_user_id', $centerUser->id)
            ->where('status', LessonStatus::COMPLETED)
            ->orderByDesc('scheduled_started_at')
            ->orderByDesc('id')
            ->paginate($request->per_page ?? 10);

        return LessonResource::collection($lessons);
    }

    /** 작성된 루틴: 이 트레이너가 이 회원에게 쓴 저장한 루틴, 최근 작성순. 카드 값은 회원앱 루틴확인, 트레이너앱 회원 루틴과 같다.
     * 임시저장은 회원에게 보이지 않아 대표에게도 보여주지 않는다 (사용자 결정 12-11, 정해야할것 대표-16)
     */
    public function routines(TrainerUserRequest $request, CenterTrainer $centerTrainer, CenterUser $centerUser)
    {
        $this->checkCenterTrainerOrFail($centerTrainer);
        $this->getTrainerUserOrFail($centerTrainer, $centerUser);

        $routines = Routine::query()
            ->where('trainer_id', $centerTrainer->trainer_id)
            ->where('center_user_id', $centerUser->id)
            ->saved()
            ->withCardValues()
            ->latest()
            ->latest('id')
            ->paginate($request->per_page ?? 10);

        return RoutineResource::collection($routines);
    }

    // 같은 대표의 다른 지점 소속도 지금 센터가 아니면 볼 수 없다
    private function checkCenterTrainerOrFail(CenterTrainer $centerTrainer): void
    {
        if ($centerTrainer->center_id !== $this->getCurrentCenterOrFail()->id) {
            throw new HttpResponseException($this->failed(CenterTrainerController::NOT_MY_CENTER_TRAINER_MESSAGE));
        }
    }

    // 지금 센터 명부 행과 그 트레이너의 연결. 없으면 failed('이 트레이너의 담당 회원이 아닙니다.') 로 끝낸다
    private function getTrainerUserOrFail(CenterTrainer $centerTrainer, CenterUser $centerUser): TrainerUser
    {
        $trainerUser = TrainerUser::query()
            ->withUserStatusValues()
            ->withActivityValues()
            ->whereManagedBy($centerTrainer->trainer_id, $centerTrainer->center_id)
            ->where('center_user_id', $centerUser->id)
            ->first();

        if (!$trainerUser) {
            throw new HttpResponseException($this->failed(self::NOT_TRAINER_USER_MESSAGE));
        }

        return $trainerUser;
    }
}
