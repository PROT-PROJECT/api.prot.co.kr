<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Models\Admin;
use App\Models\Availability;
use App\Models\BaseModel;
use App\Models\Block;
use App\Models\CenterUser;
use App\Models\Consultation;
use App\Models\Conversation;
use App\Models\Inquiry;
use App\Models\Lesson;
use App\Models\LessonJournal;
use App\Models\LessonJournalDraft;
use App\Models\LessonJournalExercise;
use App\Models\LessonJournalSet;
use App\Models\Membership;
use App\Models\Message;
use App\Models\Notice;
use App\Models\Payment;
use App\Models\PtBooking;
use App\Models\PtProduct;
use App\Models\PtTicket;
use App\Models\Review;
use App\Models\Routine;
use App\Models\RoutineExercise;
use App\Models\RoutineSet;
use App\Models\TrainerBlock;
use App\Models\TrainerCertificate;
use App\Models\TrainerProfile;
use App\Models\Workout;
use App\Models\WorkoutSet;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class AdminUtilController extends ApiController
{
    const ROUTINE_CHILD_MESSAGE = '루틴의 운동과 세트는 트레이너 회원 일지 작성에서 고쳐 주세요.';

    const NOT_TOGGLE_MESSAGE = '목록에서 켜고 끄는 값만 바꿀 수 있습니다.';

    const LESSON_JOURNAL_MESSAGE = '수업일지는 수정할 수 없습니다.';

    /*
     * 공용 수정을 받지 않는 모델의 안내 문구. 바꿀 곳이 따로 있으면 그곳을 알려 준다. 없는 모델은 NOT_TOGGLE_MESSAGE 다
     *   결제: 관리자가 고치거나 지우지 않는다 (00 Payment ADMIN). 환불은 대표 결제 내역에서 한다
     *   PT 상품: 판매 가격으로 종류(0원이면 무료 체험)를 같이 정해 관리자 PT 상품 수정으로 바꾼다 (정해야할것 10-B1)
     *   루틴: 센터, 받는 회원, 작성한 트레이너, 임시저장 여부는 서버가 정한다 (저장한 일지는 임시저장으로 되돌리지 않는다, 정해야할것 09-E)
     *   루틴 운동, 세트: 트레이너 회원 일지 작성이 정한다. 예약 신청: 상태, 시각, 이용권은 수락, 반려, 취소 흐름이 바꾼다 (07 PtBooking ADMIN)
     *   상담 신청: 목록 토글 칸이 없고 상태를 포함한 칸은 관리자 상담 신청 수정으로 바꾼다 (05 Consultation ADMIN)
     *   가능시간: 트레이너의 설정값이라 관리자 API 가 없다 (07 Availability ADMIN). 운동 기록: 회원이 루틴을 하며 남긴 값이다 (09 Workout ADMIN)
     *   리뷰, 프로필, 자격증: 관리자 수정 API 로 바꾼다 (06). 대화, 메시지, 차단: 관리자는 읽기만 한다 (12 ADMIN)
     *   수업: 상태, 예정 시각, 메모는 관리자 수업 수정으로 바꾸고 회원, 트레이너, 이용권, 회차는 바꾸지 않는다 (08 Lesson ADMIN)
     *   수업일지, 운동 행: 총평과 코멘트는 관리자 수업일지 수정으로 바꾼다. 세트 기록과 임시저장은 트레이너가 남긴 값이다 (08 LessonJournal ADMIN)
     *   명부: 이름, 연락처, 이메일, 가입일은 관리자 명부 수정으로 바꾸고 앱 계정 연결과 센터는 바꾸지 않는다 (11 CenterUser ADMIN)
     *   회원권, PT 이용권: 기간은 관리자 기간 수정으로 바꾸고 받는 회원, 담당 트레이너, 산 때의 값은 바꾸지 않는다 (11 Membership, PtTicket ADMIN)
     *   게시글: 상단 배너는 3개 확인을, 푸시 알림 발송은 게시 알림 사건을 거쳐야 해서 관리자 게시글 수정으로 바꾼다 (13 Notice ADMIN)
     *   문의: 답변은 답변 시각과 같이 바뀌어야 해서 관리자 문의 수정으로 바꾸고, 익명 여부는 회원이 접수할 때 고른 값이라 바꾸지 않는다 (14 Inquiry ADMIN)
     */
    const REFUSED_MESSAGES = [
        Payment::class => '결제 기록은 수정할 수 없습니다.',
        PtProduct::class => 'PT 상품은 PT 상품 수정에서 바꿔 주세요.',
        Routine::class => '루틴은 루틴 수정에서 바꿔 주세요.',
        RoutineExercise::class => self::ROUTINE_CHILD_MESSAGE,
        RoutineSet::class => self::ROUTINE_CHILD_MESSAGE,
        PtBooking::class => '예약 신청은 예약 신청 수정에서 바꿔 주세요.',
        Consultation::class => '상담 신청은 상담 신청 수정에서 바꿔 주세요.',
        Availability::class => '가능시간은 수정할 수 없습니다.',
        Workout::class => '운동 기록은 수정할 수 없습니다.',
        WorkoutSet::class => '운동 기록은 수정할 수 없습니다.',
        Review::class => '리뷰는 리뷰 수정에서 바꿔 주세요.',
        TrainerProfile::class => '트레이너 프로필은 트레이너 프로필 수정에서 바꿔 주세요.',
        TrainerCertificate::class => '자격증은 자격증 수정에서 바꿔 주세요.',
        Conversation::class => '대화는 수정할 수 없습니다.',
        Message::class => '메시지는 수정할 수 없습니다.',
        Block::class => '차단은 수정할 수 없습니다.',
        TrainerBlock::class => '차단은 수정할 수 없습니다.',
        Lesson::class => '수업은 수업 수정에서 바꿔 주세요.',
        LessonJournal::class => self::LESSON_JOURNAL_MESSAGE,
        LessonJournalExercise::class => self::LESSON_JOURNAL_MESSAGE,
        LessonJournalSet::class => '수업 세트 기록은 수정할 수 없습니다.',
        LessonJournalDraft::class => '수업일지 임시저장은 수정할 수 없습니다.',
        CenterUser::class => '회원 명부는 명부 수정에서 바꿔 주세요.',
        Membership::class => '회원권은 회원권 기간 수정에서 바꿔 주세요.',
        PtTicket::class => 'PT 이용권은 PT 이용권 기간 수정에서 바꿔 주세요.',
        Notice::class => '게시글은 게시글 수정에서 바꿔 주세요.',
        Inquiry::class => '문의는 문의 수정에서 바꿔 주세요.',
    ];

    /**
     * model_url에서 모델 클래스와 ID를 추출
     * model_url 예: /api/admin/categories/5
     * FormRequest 규칙 밖에서 받는 값이라 글자가 아니면(빠졌거나 배열) 찾지 못한 것으로 둔다
     */
    private function resolveModel(mixed $modelUrl)
    {
        if (!is_string($modelUrl)) {
            return null;
        }

        $path = parse_url($modelUrl, PHP_URL_PATH);
        $segments = array_values(array_filter(explode('/', $path)));

        $id = array_pop($segments);
        $resource = array_pop($segments);

        // /자원/id 모양이 아니면('abc', '5', '/') 자원 이름이 없다
        if ($resource === null) {
            return null;
        }

        $modelName = Str::studly(Str::singular($resource));
        $modelClass = "App\\Models\\{$modelName}";

        if (!class_exists($modelClass)) {
            return null;
        }

        return $modelClass::find($id);
    }

    /**
     * 순서 위/아래 (관리자 목록 부품이 부르는 이름)
     */
    public function sequence(Request $request)
    {
        return $this->order($request);
    }

    /**
     * 정렬 순서 변경
     */
    public function order(Request $request)
    {
        $model = $this->resolveModel($request->model_url);

        if (!$model) {
            return $this->failed('대상을 찾을 수 없습니다.');
        }

        // 루틴 운동과 세트의 순서는 트레이너가 저장한 배열 순서이고, 아래 이웃 고르기가 루틴으로 묶지 않아 다른 루틴 행과 자리를 바꾼다
        if ($model instanceof RoutineExercise || $model instanceof RoutineSet) {
            return $this->failed(self::ROUTINE_CHILD_MESSAGE);
        }

        // 수업일지 운동 행 순서는 수업을 시작할 때의 루틴 순서이고, 이웃 고르기가 일지로 묶지 않아 다른 일지 행과 자리를 바꾼다
        if ($model instanceof LessonJournalExercise) {
            return $this->failed('수업일지의 운동 순서는 바꿀 수 없습니다.');
        }

        $direction = $request->direction;
        $orderColumn = 'order';

        // 노출순서 칸이 없는 모델(대화, 메시지 등)은 아래 이웃 찾기가 오류(500)로 끝나서 먼저 돌려보낸다
        if (!Schema::hasColumn($model->getTable(), $orderColumn)) {
            return $this->failed('순서를 바꿀 수 없는 대상입니다.');
        }

        $query = $model->newQuery();

        if (isset($model->type)) {
            $query->where('type', $model->type);
        }
        if (isset($model->parent_id)) {
            $query->where('parent_id', $model->parent_id);
        }
        if (isset($model->depth)) {
            $query->where('depth', $model->depth);
        }
        // 센터마다 따로 보이는 목록(PT 상품, 회원권 상품)은 다른 센터 행과 자리를 바꾸면 그 센터 화면 순서가 그대로라 같은 센터 행끼리만 이웃으로 본다
        if (isset($model->center_id)) {
            $query->where('center_id', $model->center_id);
        }

        // 위로는 목록에서 한 칸 위다. 큰 값이 먼저인 모델(AutoOrder 의 isOrderDescending)은 더 큰 값 쪽이 위다
        $isDescending = method_exists($model, 'isOrderDescending') && $model->isOrderDescending();
        $movesToLarger = $isDescending ? $direction === 'up' : $direction !== 'up';

        if ($movesToLarger) {
            $neighbor = $query->where($orderColumn, '>', $model->$orderColumn)
                ->orderBy($orderColumn, 'asc')
                ->first();
        } else {
            $neighbor = $query->where($orderColumn, '<', $model->$orderColumn)
                ->orderBy($orderColumn, 'desc')
                ->first();
        }

        if ($neighbor) {
            $tempOrder = $model->$orderColumn;
            $model->update([$orderColumn => $neighbor->$orderColumn]);
            $neighbor->update([$orderColumn => $tempOrder]);
        }

        return $this->success();
    }

    /**
     * 필드 직접 업데이트 (관리자 목록 토글)
     */
    public function update(Request $request)
    {
        $model = $this->resolveModel($request->model_url);

        if (!$model) {
            return $this->failed('대상을 찾을 수 없습니다.');
        }

        // 관리자 계정(admins)은 여기서 고치지 않는다 (확인 없이 다른 관리자의 이메일, 비밀번호까지 바뀐다)
        if ($model instanceof Admin) {
            return $this->failed('관리자 계정은 이 방법으로 수정할 수 없습니다.');
        }

        /*
         * 모델과 칸을 가리지 않는 API 라 모델이 정한 목록 토글 칸(BaseModel::ADMIN_TOGGLE_FIELDS)에 0, 1 만 받는다.
         * 막을 칸을 하나씩 더하는 방식은 계정을 나누며 이름이 바뀐 칸(센터 대표 owner_id, 기기 토큰과 알림의 account_id)이나
         * 지금 센터(center_id), 비밀번호처럼 빠진 칸이 검사 없이 들어가 남의 센터, 푸시, 계정을 넘겨받을 수 있었다.
         * 표에 없는 칸(guest_id 등)은 Laravel 이 버리므로 보지 않는다
         */
        $toggleFields = $model instanceof BaseModel ? $model::ADMIN_TOGGLE_FIELDS : [];
        $data = collect($request->except(['model_url']))->only(Schema::getColumnListing($model->getTable()));

        $isToggleOnly = $data->keys()->diff($toggleFields)->isEmpty()
            && $data->every(fn ($value) => in_array($value, [0, 1, '0', '1', true, false], true));

        if (!$isToggleOnly) {
            return $this->failed(self::REFUSED_MESSAGES[$model::class] ?? self::NOT_TOGGLE_MESSAGE);
        }

        // 토글로 '나만 보기'를 켠 것은 관리자 비공개다. 이미 켜져 있던 후기에도 표시를 남긴다
        if ($model instanceof Review && $data->has('is_private')) {
            $model->hidden_by_admin = (int) (bool) $data['is_private'];
        }

        $model->update($data->all());

        return $this->success();
    }
}
