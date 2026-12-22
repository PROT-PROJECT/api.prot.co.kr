<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\NotificationType;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\InquiryRequest;
use App\Http\Resources\InquiryResource;
use App\Models\Inquiry;
use App\Services\Notifier;
use Illuminate\Support\Facades\DB;

/*
 * 대표 웹 대시보드 위 헬스장 문의 내역 패널 (목록, 미응답 칩 건수)과 문의 상세의 답변 전송. 지금 센터의 문의만 다룬다.
 * 03 대시보드 문의 카드도 목록(per_page 5)과 건수를 쓴다. 익명 문의는 문의한 회원을 내려주지 않는다 (InquiryResource, 정해야할것 14-B)
 */
class InquiryController extends ApiController
{
    /** 칩 숫자 (전체, 미응답). 미응답은 03 대시보드 KPI 응답 대기 요청의 지금 값과 같은 조건이다 (Inquiry::countPendingOf)
     */
    public function summary()
    {
        $center = $this->getCurrentCenterOrFail();

        return $this->success([
            'total_count' => Inquiry::query()->where('center_id', $center->id)->count(),
            'pending_count' => Inquiry::countPendingOf($center->id),
        ]);
    }

    /** 목록. 전체 칩은 status 없이, 미응답 칩은 status PENDING 으로 거르고 최신순이다. 명부에서 지운 회원도 이름이 보이고 탈퇴는 회원 계정의 deleted_at 으로 구분한다
     */
    public function index(InquiryRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $inquiries = Inquiry::query()
            ->where('center_id', $center->id)
            ->filterBy($request->safe()->only(['status']))
            ->with('centerUser.user')
            ->latest()
            ->latest('id')
            ->paginate($request->per_page ?? 10);

        return InquiryResource::collection($inquiries);
    }

    /** 문의 상세 (제목, 본문, 첨부 사진). 같은 대표의 다른 지점 문의도 지금 센터가 아니면 막는다
     */
    public function show(Inquiry $inquiry)
    {
        $center = $this->getCurrentCenterOrFail();

        if ($inquiry->center_id !== $center->id) {
            return $this->failed(Inquiry::NOT_MY_CENTER_SHOW_MESSAGE);
        }

        return $this->success(InquiryResource::make($inquiry->load('centerUser.user')));
    }

    /** 답변 전송. 미응답 문의에만 한 번 받고 보낸 답변은 고치지 않는다 (정해야할것 14-C). 문의한 회원에게 답변 알림이 간다 (익명 문의도 보낸다)
     */
    public function answer(InquiryRequest $request, Inquiry $inquiry)
    {
        $center = $this->getCurrentCenterOrFail();

        if ($inquiry->center_id !== $center->id) {
            return $this->failed(Inquiry::NOT_MY_CENTER_ANSWER_MESSAGE);
        }

        // 알림 받을 회원 계정은 트랜잭션 밖에서 읽는다 (트랜잭션 안에서는 문의 행만 잡는다)
        $centerUser = $inquiry->load('centerUser.user')->centerUser;

        $result = DB::transaction(function () use ($request, $inquiry, $center, $centerUser) {
            /*
             * 같은 문의에 답변 두 개가 동시에 오면 문의 행 잠금으로 줄을 세워 다시 읽은 문의가 미응답일 때만 받는다.
             * 뒤 요청은 앞 요청이 채운 답변 시각을 보고 막혀 답변과 알림이 한 번만 생긴다
             */
            $pendingInquiry = Inquiry::query()->lockForUpdate()->findOrFail($inquiry->id);

            if ($pendingInquiry->answered_at !== null) {
                return Inquiry::ALREADY_ANSWERED_MESSAGE;
            }

            $pendingInquiry->update([
                'answer' => $request->answer,
                'answered_at' => now()->format('Y-m-d H:i:s'),
            ]);

            // 대표가 명부에서 지운 회원에게는 보내지 않는다. 앱과 이어지지 않은 명부 행은 user 가 null 이라 Notifier 가, 탈퇴한 회원은 알림 잡이 뺀다 (커밋 뒤에 보낸다)
            if (!$centerUser->trashed()) {
                Notifier::send([$centerUser->user], NotificationType::INQUIRY_ANSWERED, $center->name, Inquiry::ANSWERED_NOTIFICATION_MESSAGE, $pendingInquiry);
            }

            return $pendingInquiry;
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(InquiryResource::make($result->refresh()->load('centerUser.user')));
    }
}
