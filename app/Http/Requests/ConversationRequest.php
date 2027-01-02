<?php

namespace App\Http\Requests;

use App\Enums\ConversationReportReason;
use App\Enums\ConversationReportStatus;
use App\Enums\ConversationType;
use App\Models\Admin;
use App\Models\ConversationReport;
use Illuminate\Validation\Rule;

// 회원 대화 목록과 트레이너와 대화 열기, 관리자 대화 목록 (isAdmin 분기). 트레이너는 Trainer\ConversationRequest, 대표는 Owner\ConversationRequest 를 쓴다
class ConversationRequest extends BaseFormRequest
{
    public function index()
    {
        if ($this->isAdmin) {
            return [
                'center_id' => ['nullable', 'integer'],
                'type' => ['nullable', ConversationType::ruleIn()],
                // 신고 처리 상태로 거르기
                'report_status' => ['nullable', ConversationReportStatus::ruleIn()],
                'assignee' => ['nullable', Rule::in([Admin::ASSIGNEE_ME, Admin::ASSIGNEE_NONE])],
                'word' => ['nullable', 'string', 'max:50'],
                // 대화를 연 날(created_at) 기준. 끝 날짜는 그날 23:59:59 까지다
                'started_at' => ['nullable', 'date'],
                'ended_at' => ['nullable', 'date', 'after_or_equal:started_at'],
                'order_by' => ['nullable', 'in:id,created_at'],
                'order_direction' => ['nullable', 'in:asc,desc'],
                'per_page' => ['nullable', 'integer', 'min:1'],
            ];
        }

        return [
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    // 트레이너 프로필 메시지 버튼
    public function store()
    {
        return [
            'trainer_id' => ['required', 'integer'],
        ];
    }

    // 대화 신고 사유
    public function report()
    {
        return [
            'reason' => ['required', 'string', ConversationReportReason::ruleIn()],
        ];
    }

    public function assign()
    {
        return [
            'admin_id' => ['required', 'integer'],
        ];
    }

    public function handleReports()
    {
        return [
            'last_report_id' => ['required', 'integer'],
            'result_message' => ['nullable', 'string', 'max:' . ConversationReport::RESULT_MAX_LENGTH],
            // 화면에서 본 이의제기 (신고 번호)
            'appealed_report_ids' => ['nullable', 'array'],
            'appealed_report_ids.*' => ['integer'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
