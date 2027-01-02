<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\ConversationRequest;
use App\Http\Resources\ConversationResource;
use App\Models\Admin;
use App\Models\Conversation;
use App\Models\ConversationReport;
use Illuminate\Database\Eloquent\Builder;

/*
 * 대화 목록과 상세. 대화는 회원, 트레이너, 대표, 수업 종료가 만들어 등록이 없고,
 * 주고받은 기록이라 관리자가 고치거나 지우지 않는다. 공용 PATCH /api/admin/update 도 막는다 (AdminUtilController)
 * 회원, 트레이너가 신고한 대화는 처리 상태로 걸러 처리 완료로 바꾼다 (사용자 지시 12-14)
 */
class ConversationController extends ApiController
{
    public function index(ConversationRequest $request)
    {
        $query = Conversation::query()
            ->with(['center', 'centerUser', 'trainer', 'assignedAdmin'])
            ->withCount(['reports', 'reports as pending_reports_count' => fn (Builder $reportQuery) => $reportQuery->pending()])
            ->when($request->filled('center_id'), function (Builder $query) use ($request) {
                $query->where('center_id', $request->center_id);
            })
            ->when($request->filled('type'), function (Builder $query) use ($request) {
                $query->where('type', $request->type);
            })
            ->when($request->filled('report_status'), function (Builder $query) use ($request) {
                $query->whereReportStatus($request->report_status);
            })
            ->when($request->filled('assignee'), function (Builder $query) use ($request) {
                $query->whereAssignee($request->assignee, auth()->user());
            })
            ->when($request->filled('word'), function (Builder $query) use ($request) {
                $query->where(fn (Builder $wordQuery) => $wordQuery
                    ->whereHas('centerUser', fn (Builder $centerUserQuery) => $centerUserQuery->where('name', $request->word))
                    ->orWhereHas('trainer', fn (Builder $trainerQuery) => $trainerQuery->where('name', 'like', '%' . $request->word . '%')));
            })
            ->whereWithinDays('created_at', $request->started_at, $request->ended_at)
            ->withExists($this->urgentReports());

        // 처리 전 긴급 신고가 있는 대화를 정렬 조건과 상관없이 먼저 보인다
        $query->orderByDesc('is_urgent');

        // 목록 헤더 클릭 정렬. 허용 컬럼만 받는다 (ConversationRequest 의 order_by)
        $this->sortByRequest($query, $request);

        return ConversationResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(Conversation $conversation)
    {
        // 담당자가 상세 화면을 처음 연 시각을 남긴다 (최초 확인, opened=1). 목록이 요약을 받는 요청과 다른 관리자가 본 것은 세지 않는다
        if (request()->boolean('opened') && $conversation->assigned_admin_id === auth()->id()) {
            $conversation->reports()->pending()->whereNull('first_checked_at')->update(['first_checked_at' => now()->format('Y-m-d H:i:s')]);
        }

        return $this->success(ConversationResource::make($this->loadDetail($conversation)));
    }

    public function assign(ConversationRequest $request, Conversation $conversation)
    {
        $rejectedMessage = $conversation->assignAdmin($request->admin_id);

        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        return $this->success(ConversationResource::make($this->loadDetail($conversation->refresh())));
    }

    // 대화 원문은 다른 관리자의 승인이 있어야 연다. 승인 신청과 확인은 Spring 에만 있어 이 서버는 열지 않는다
    public function original(Conversation $conversation)
    {
        return $this->failed($conversation->getOriginalRejectedMessage(auth()->user()) ?? Admin::APPROVAL_NEEDED_MESSAGE);
    }

    /** 신고 처리 완료. 관리자가 상세에서 본 신고(last_report_id 까지)를 지금 처리한 것으로 바꾼다. 보는 사이 들어온 신고는 처리 전으로 남는다. 처리한 뒤에는 같은 대화를 다시 신고할 수 있고, 탈퇴한 사람의 메시지도 지워진다 (ErasesPersonalInfo)
     */
    public function handleReports(ConversationRequest $request, Conversation $conversation)
    {
        if ($conversation->assigned_admin_id !== auth()->id()) {
            return $this->failed(Admin::NOT_ASSIGNED_HANDLE_MESSAGE);
        }

        $rejectedMessage = ConversationReport::handleUpTo($conversation, (int) $request->last_report_id, $request->filled('result_message') ? $request->result_message : null, array_map('intval', (array) $request->appealed_report_ids));

        return $rejectedMessage ? $this->failed($rejectedMessage) : $this->success();
    }

    private function urgentReports(): array
    {
        return ['reports as is_urgent' => fn (Builder $reportQuery) => $reportQuery->pending()->whereIn('reason', ConversationReport::URGENT_REASONS)];
    }

    private function loadDetail(Conversation $conversation): Conversation
    {
        return $conversation
            ->loadExists($this->urgentReports())
            ->load([
                'center',
                'centerUser.user',
                'trainer',
                'assignedAdmin',
                'reports' => fn ($reportQuery) => $reportQuery->with(['user', 'trainer'])->latest('id'),
            ])
            ->loadCount('messages');
    }
}
