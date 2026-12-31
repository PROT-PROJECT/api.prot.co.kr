<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\LessonStatus;
use App\Enums\NotificationType;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\LessonRestoreRequest;
use App\Http\Resources\LessonResource;
use App\Models\Lesson;
use App\Models\PtTicket;
use App\Services\Notifier;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

// 트레이너의 노쇼 처리와 회차 복구
class LessonAttendanceController extends ApiController
{
    /** 수업 확인 현황: 확인을 요청했거나 차감, 복구한 내 수업 (지금 센터, 최근 30건)
     */
    public function index()
    {
        $center = $this->getCurrentCenterOrFail();

        $lessons = Lesson::query()
            ->with(['centerUser', 'ptTicket', 'center'])
            ->where('trainer_id', auth()->id())
            ->where('center_id', $center->id)
            ->where(fn ($query) => $query->whereNotNull('member_confirm_status')->orWhere('is_late_canceled', 1)->orWhereNotNull('restored_at'))
            ->orderByDesc('scheduled_started_at')
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        return LessonResource::collection($lessons);
    }

    /** 예약 시간이 시작됐는데 시작하지 않은 수업을 노쇼로 남긴다. 1회가 차감된다
     */
    public function noShow(Lesson $lesson)
    {
        return $this->change($lesson, function (Lesson $lesson) {
            if ($lesson->status !== LessonStatus::SCHEDULED || Carbon::parse($lesson->scheduled_started_at)->gt(now())) {
                return '노쇼로 처리할 수 있는 수업이 아닙니다.';
            }

            $lesson->update(['status' => LessonStatus::CANCELED, 'is_late_canceled' => 1, 'is_no_show' => 1]);
            Notifier::send([$lesson->centerUser->user], NotificationType::LESSON_NO_SHOW, $lesson->trainer->name, '노쇼로 처리되어 PT 1회가 차감됐어요', $lesson);

            return null;
        });
    }

    /** 취소 마감이 지난 뒤 회원이 미리 연락한 수업을 기한 후 취소로 남긴다. 노쇼가 아니고 1회가 차감된다
     */
    public function lateCancel(Lesson $lesson)
    {
        return $this->change($lesson, function (Lesson $lesson) {
            if ($lesson->status !== LessonStatus::SCHEDULED || Carbon::parse($lesson->scheduled_started_at)->gt(now())) {
                return '기한 후 취소로 처리할 수 있는 수업이 아닙니다.';
            }

            $lesson->update(['status' => LessonStatus::CANCELED, 'is_late_canceled' => 1, 'is_no_show' => 0]);
            Notifier::send([$lesson->centerUser->user], NotificationType::LESSON_CANCELED, $lesson->trainer->name, '기한 후 취소로 처리되어 PT 1회가 차감됐어요', $lesson);

            return null;
        });
    }

    /** 마감 뒤 취소, 노쇼로 차감한 1회를 되돌린다. 수업마다 한 번, 이용권을 살 때 허용한 경우에만
     */
    public function restore(LessonRestoreRequest $request, Lesson $lesson)
    {
        return $this->change($lesson, function (Lesson $lesson) use ($request) {
            $ptTicket = $lesson->pt_ticket_id === null ? null : PtTicket::withTrashed()->lockForUpdate()->find($lesson->pt_ticket_id);

            if ((int) $lesson->is_late_canceled !== 1 || $lesson->restored_at !== null || $ptTicket === null || $ptTicket->refunded_at !== null) {
                return '복구할 수 있는 수업이 아닙니다.';
            }

            if (!$ptTicket->isRestorableNow()) {
                return '이 이용권은 회차를 복구할 수 없습니다.';
            }

            // 확정한 정산 금액과 어긋나지 않게 마감에 들어간 수업은 트레이너가 되돌리지 않는다
            if ($lesson->isSettled()) {
                return '정산을 마감한 수업은 복구할 수 없습니다.';
            }

            $lesson->update(['is_late_canceled' => 0, 'restored_at' => now()->format('Y-m-d H:i:s'), 'restore_reason' => $request->reason]);
            $ptTicket->decrementRoundsAfter($lesson->round);

            $name = $lesson->centerUser->name;
            Notifier::send([$lesson->centerUser->user], NotificationType::LESSON_RESTORED, $lesson->trainer->name, 'PT 1회가 복구됐어요', $lesson);
            Notifier::sendToOwner($lesson->center, NotificationType::OWNER_LESSON_RESTORED, "{$lesson->trainer->name} 트레이너가 회차를 복구했어요", "{$name} 회원 · {$request->reason}");

            return null;
        }, locksCenter: true);
    }

    private function change(Lesson $lesson, callable $change, bool $locksCenter = false)
    {
        $this->checkTrainerLessonOrFail($lesson);

        $rejectedMessage = DB::transaction(fn () => $change(Lesson::lockForLessonNotice($lesson, $locksCenter)));

        if ($rejectedMessage !== null) {
            return $this->failed($rejectedMessage);
        }

        return $this->success(LessonResource::make($lesson->refresh()->loadTrainerDetail()));
    }
}
