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

    private function resolveModel(mixed $modelUrl)
    {
        if (!is_string($modelUrl)) {
            return null;
        }

        $path = parse_url($modelUrl, PHP_URL_PATH);
        $segments = array_values(array_filter(explode('/', $path)));

        $id = array_pop($segments);
        $resource = array_pop($segments);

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

    public function sequence(Request $request)
    {
        return $this->order($request);
    }

    public function order(Request $request)
    {
        $model = $this->resolveModel($request->model_url);

        if (!$model) {
            return $this->failed('대상을 찾을 수 없습니다.');
        }

        if ($model instanceof RoutineExercise || $model instanceof RoutineSet) {
            return $this->failed(self::ROUTINE_CHILD_MESSAGE);
        }

        if ($model instanceof LessonJournalExercise) {
            return $this->failed('수업일지의 운동 순서는 바꿀 수 없습니다.');
        }

        $direction = $request->direction;
        $orderColumn = 'order';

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
        if (isset($model->center_id)) {
            $query->where('center_id', $model->center_id);
        }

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

    public function update(Request $request)
    {
        $model = $this->resolveModel($request->model_url);

        if (!$model) {
            return $this->failed('대상을 찾을 수 없습니다.');
        }

        if ($model instanceof Admin) {
            return $this->failed('관리자 계정은 이 방법으로 수정할 수 없습니다.');
        }

        $toggleFields = $model instanceof BaseModel ? $model::ADMIN_TOGGLE_FIELDS : [];
        $data = collect($request->except(['model_url']))->only(Schema::getColumnListing($model->getTable()));

        $isToggleOnly = $data->keys()->diff($toggleFields)->isEmpty()
            && $data->every(fn ($value) => in_array($value, [0, 1, '0', '1', true, false], true));

        if (!$isToggleOnly) {
            return $this->failed(self::REFUSED_MESSAGES[$model::class] ?? self::NOT_TOGGLE_MESSAGE);
        }

        $model->update($data->all());

        return $this->success();
    }
}
