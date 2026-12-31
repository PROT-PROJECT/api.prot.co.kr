<?php

namespace App\Http\Requests;

use App\Enums\ConversationReportReason;
use App\Enums\ConversationReportStatus;
use App\Enums\ConversationType;
use App\Models\Admin;
use App\Models\ConversationReport;
use Illuminate\Validation\Rule;

class ConversationRequest extends BaseFormRequest
{
    public function index()
    {
        if ($this->isAdmin) {
            return [
                'center_id' => ['nullable', 'integer'],
                'type' => ['nullable', ConversationType::ruleIn()],
                'report_status' => ['nullable', ConversationReportStatus::ruleIn()],
                'assignee' => ['nullable', Rule::in([Admin::ASSIGNEE_ME, Admin::ASSIGNEE_NONE])],
                'word' => ['nullable', 'string', 'max:50'],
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

    public function store()
    {
        return [
            'trainer_id' => ['required', 'integer'],
        ];
    }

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
