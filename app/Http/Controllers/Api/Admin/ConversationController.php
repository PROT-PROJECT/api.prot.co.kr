<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\ConversationRequest;
use App\Http\Resources\ConversationResource;
use App\Models\Admin;
use App\Models\Conversation;
use App\Models\ConversationReport;
use Illuminate\Database\Eloquent\Builder;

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

        $this->sortByRequest($query, $request);

        return ConversationResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(Conversation $conversation)
    {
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

    public function original(ConversationRequest $request, Conversation $conversation)
    {
        $rejectedMessage = $conversation->recordOriginalAccess(auth()->user(), $request->reason);

        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        return $this->success(ConversationResource::make($this->loadDetail($conversation)->load([
            'messages' => fn ($messageQuery) => $messageQuery->with('sender')->oldest('id'),
        ])));
    }

    public function handleReports(ConversationRequest $request, Conversation $conversation)
    {
        if ($conversation->assigned_admin_id !== auth()->id()) {
            return $this->failed(Admin::NOT_ASSIGNED_HANDLE_MESSAGE);
        }

        $handledCount = $conversation->reports()->pending()->where('id', '<=', $request->last_report_id)->update(['handled_at' => now()->format('Y-m-d H:i:s')]);

        return $handledCount === 0 ? $this->failed(ConversationReport::NOTHING_TO_HANDLE_MESSAGE) : $this->success();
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
