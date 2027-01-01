<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\InquiryRequest;
use App\Http\Resources\InquiryResource;
use App\Models\Admin;
use App\Models\Inquiry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/*
 * 문의 관리. 문의는 회원이 앱에서 접수해 등록이 없다. 답변은 답변 시각과 같이 바뀌어야 해서 목록 토글을 두지 않고(ADMIN_TOGGLE_FIELDS 없음)
 * 이 수정 API 로 바꾸고, 공용 PATCH /api/admin/update 는 문의를 막는다 (정해야할것 00-20). 관리자는 익명 문의도 문의한 회원을 본다
 */
class InquiryController extends ApiController
{
    const DELETE_NOT_ALLOWED_MESSAGE = '배정된 담당자나 최고 관리자만 문의를 삭제할 수 있습니다.';

    public function index(InquiryRequest $request)
    {
        // 답변 상태, 유형, 익명 여부 조건은 Inquiry::filterBy 다. 기간은 접수 시각(created_at)이다
        $query = Inquiry::query()
            ->with(['centerUser', 'assignedAdmin'])
            ->when($request->filled('center_id'), function (Builder $query) use ($request) {
                $query->where('center_id', $request->center_id);
            })
            ->when($request->filled('assignee'), function (Builder $query) use ($request) {
                $query->whereAssignee($request->assignee, auth()->user());
            })
            ->filterBy($request->safe()->except('word'))
            // 가린 제목, 내용은 검색어로도 알아낼 수 없게 사건번호(Q-12, 12)로만 찾는다
            ->when($request->filled('word'), function (Builder $query) use ($request) {
                $query->where('id', preg_match('/^\s*(?:q-?)?(\d{1,18})\s*$/i', $request->word, $found) ? (int) $found[1] : 0);
            })
            ->whereWithinDays('created_at', $request->started_at, $request->ended_at);

        // 목록 헤더 클릭 정렬. 허용 컬럼만 받는다 (InquiryRequest 의 order_by)
        $this->sortByRequest($query, $request);

        return InquiryResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(Inquiry $inquiry)
    {
        return $this->success(InquiryResource::make($inquiry->load(['center', 'centerUser', 'assignedAdmin'])));
    }

    public function assign(InquiryRequest $request, Inquiry $inquiry)
    {
        $rejectedMessage = $inquiry->assignAdmin($request->admin_id);

        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        return $this->success(InquiryResource::make($inquiry->refresh()->load(['center', 'centerUser', 'assignedAdmin'])));
    }

    public function original(InquiryRequest $request, Inquiry $inquiry)
    {
        $rejectedMessage = $inquiry->recordOriginalAccess(auth()->user(), $request->purpose, $request->reason);

        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        return $this->success(InquiryResource::make($inquiry->load(['center', 'centerUser', 'assignedAdmin'])));
    }

    /** 유형, 제목, 내용, 답변을 고친다. 답변이 비어 있다가 채워지면 답변 시각을 지금으로, 답변을 비우면 답변 시각을 비우고, 답변이 있는 채로 고치면 답변 시각은 그대로다.
     * 데이터를 바로잡는 수정이라 답변 알림을 보내지 않는다. 센터, 문의한 회원, 익명 여부는 바꾸지 않는다
     */
    public function update(InquiryRequest $request, Inquiry $inquiry)
    {
        $contents = $request->safe()->only(['description', 'answer']);

        // 내용과 답변은 원문을 열람할 수 있는 담당자만 고친다
        if ($contents !== [] && ($rejectedMessage = $inquiry->getOriginalRejectedMessage(auth()->user()))) {
            return $this->failed($rejectedMessage);
        }

        // 제목도 원문이라 배정된 담당자만 고친다
        if ($request->safe()->has('title') && $inquiry->assigned_admin_id !== auth()->id()) {
            return $this->failed(Admin::NOT_ASSIGNED_MESSAGE);
        }

        $updatedInquiry = DB::transaction(function () use ($request, $inquiry, $contents) {
            // 대표 답변과 줄을 서게 문의 행을 잡고 지금 답변 시각을 다시 읽는다 (잠그기 전에 대표가 답변했으면 그 시각을 남긴다)
            $lockedInquiry = Inquiry::query()->lockForUpdate()->findOrFail($inquiry->id);
            // 제목은 원문을 열람한 화면만 보낸다. 안 보내면 그대로 둔다
            $values = [...$request->safe()->only(['type', 'title']), ...$contents];

            if (array_key_exists('answer', $contents)) {
                $values['answered_at'] = $contents['answer'] === null ? null : ($lockedInquiry->answered_at ?? now()->format('Y-m-d H:i:s'));
            }

            $lockedInquiry->update($values);

            return $lockedInquiry;
        });

        return $this->success(InquiryResource::make($updatedInquiry->refresh()->load(['center', 'centerUser', 'assignedAdmin'])));
    }

    // 다른 모델이 참조하지 않아 행을 지운다. 첨부 사진은 모델 삭제 이벤트가 지워서 행마다 지운다 (답변 알림은 목록에 남고 가리키는 행만 없어진다)
    public function destroy(InquiryRequest $request)
    {
        $isDeleted = DB::transaction(function () use ($request) {
            // 담당자 배정과 줄을 서게 행을 잡고 확인한다. 하나라도 삭제할 수 없으면 모두 남긴다
            $inquiries = Inquiry::query()->whereIn('id', $request->ids)->lockForUpdate()->get();
            $admin = auth()->user();

            if (!$admin->isSuper() && $inquiries->contains(fn (Inquiry $inquiry) => $inquiry->assigned_admin_id !== $admin->id)) {
                return false;
            }

            $inquiries->each(fn (Inquiry $inquiry) => $inquiry->delete());

            return true;
        });

        return $isDeleted ? $this->success() : $this->failed(self::DELETE_NOT_ALLOWED_MESSAGE);
    }
}
