<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\ConsultationPurpose;
use App\Enums\ConsultationStatus;
use App\Enums\NotificationType;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\ConsultationRequest;
use App\Http\Resources\ConsultationResource;
use App\Models\Center;
use App\Models\Consultation;
use App\Services\Notifier;
use Closure;
use Illuminate\Support\Facades\DB;

/*
 * 대표 회원 상담 신청 내역 (목록, 분류 탭 건수, 캘린더)과 상담 신청 확인 패널의 수락, 반려. 지금 센터의 상담만 다룬다.
 * 확인 패널은 누른 행 값을 그려 상세 API 가 없다. 03 대시보드 상담 카드도 목록(per_page 5)과 건수를 쓴다
 */
class ConsultationController extends ApiController
{
    /** 목록. 분류 탭(미응답은 status, 회원권 등록과 PT 등록은 purpose), 검색칸(회원 이름), 기간 버튼(신청일)으로 거르고 최신순이다
     */
    public function index(ConsultationRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $consultations = Consultation::query()
            ->where('center_id', $center->id)
            ->filterBy($request->validated())
            ->with('centerUser.user')
            ->latest()
            ->latest('id')
            ->paginate($request->per_page ?? 10);

        return ConsultationResource::collection($consultations);
    }

    /** 분류 탭 건수. 목록과 같은 센터, 검색어, 기간으로 세고 탭(상태, 방문 목적) 조건은 받지 않는다 (Owner\ConsultationRequest::counts). 키는 enum 값이다
     */
    public function counts(ConsultationRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $groups = Consultation::query()
            ->where('center_id', $center->id)
            ->filterBy($request->validated())
            ->selectRaw('status, purpose, count(*) as count')
            ->groupBy('status', 'purpose')
            ->get();

        $countOf = fn (string $column, string $value) => (int) $groups->where($column, $value)->sum('count');

        return $this->success([
            'total' => (int) $groups->sum('count'),
            'statuses' => collect(ConsultationStatus::getValues())->mapWithKeys(fn (string $status) => [$status => $countOf('status', $status)])->all(),
            'purposes' => collect(ConsultationPurpose::getValues())->mapWithKeys(fn (string $purpose) => [$purpose => $countOf('purpose', $purpose)])->all(),
        ]);
    }

    /** 캘린더. 방문 일시가 기간(시작일 00:00:00 ~ 끝일 23:59:59) 안인 상담 가운데 시간 칸을 차지하는 미응답, 수락만 페이지 없이 방문 순서로 내려준다 (정해야할것 05-1).
     * 캘린더의 기간은 신청일이 아니라 방문 일시라 목록 거르기에는 분류 탭과 검색어만 넘긴다
     */
    public function calendar(ConsultationRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $consultations = Consultation::query()
            ->where('center_id', $center->id)
            ->filterBy($request->safe()->only(['status', 'purpose', 'word']))
            ->occupyingSlot()
            ->whereWithinDays('visited_at', $request->started_at, $request->ended_at)
            ->with('centerUser.user')
            ->orderBy('visited_at')
            ->orderBy('id')
            ->get();

        return ConsultationResource::collection($consultations);
    }

    /** 수락. 방문 시간이 지난 미응답 상담은 반려만 받는다 (정해야할것 05-5). 회원에게 알림이 간다
     */
    public function accept(Consultation $consultation)
    {
        return $this->answer($consultation, function (Consultation $pendingConsultation, Center $center) {
            if ($pendingConsultation->isPast()) {
                return '방문 시간이 지난 상담 신청은 수락할 수 없습니다.';
            }

            $pendingConsultation->update([
                'status' => ConsultationStatus::ACCEPTED,
                'answered_at' => now()->format('Y-m-d H:i:s'),
            ]);

            Notifier::send([$pendingConsultation->centerUser->user], NotificationType::CONSULTATION_ACCEPTED, $center->name, '상담 신청이 수락됐어요', $pendingConsultation);

            return null;
        });
    }

    /** 반려. 반려 사유를 받고 방문 시간이 지난 미응답 상담도 반려한다. 반려된 시는 다시 신청할 수 있다. 회원에게 반려 사유와 함께 알림이 간다
     */
    public function reject(ConsultationRequest $request, Consultation $consultation)
    {
        return $this->answer($consultation, function (Consultation $pendingConsultation, Center $center) use ($request) {
            $pendingConsultation->update([
                'status' => ConsultationStatus::REJECTED,
                'reject_reason' => $request->reject_reason,
                'answered_at' => now()->format('Y-m-d H:i:s'),
            ]);

            Notifier::send([$pendingConsultation->centerUser->user], NotificationType::CONSULTATION_REJECTED, $center->name, "상담 신청이 반려됐어요. {$request->reject_reason}", $pendingConsultation);

            return null;
        });
    }

    /*
     * 수락, 반려가 같이 쓰는 처리 순서. 지금 센터의 상담인지 보고, 같은 신청의 두 번 처리나 수락과 반려가 동시에 오면 상담 행 잠금으로 줄을 세워
     * 다시 읽은 상태가 미응답일 때만 $answer 를 부른다 (뒤 요청은 앞 요청이 바꾼 상태를 본다).
     * $answer 는 잠근 상담과 지금 센터를 받아 처리하고, 처리하지 못하면 그 문구를, 처리했으면 null 을 돌려준다
     */
    private function answer(Consultation $consultation, Closure $answer)
    {
        $center = $this->getCurrentCenterOrFail();

        if ($consultation->center_id !== $center->id) {
            return $this->failed(Consultation::NOT_MY_CENTER_MESSAGE);
        }

        $result = DB::transaction(function () use ($consultation, $center, $answer) {
            $pendingConsultation = Consultation::query()->lockForUpdate()->findOrFail($consultation->id);

            if ($pendingConsultation->status !== ConsultationStatus::PENDING) {
                return Consultation::ALREADY_ANSWERED_MESSAGE;
            }

            return $answer($pendingConsultation, $center) ?? $pendingConsultation;
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(ConsultationResource::make($result->load('centerUser.user')));
    }
}
