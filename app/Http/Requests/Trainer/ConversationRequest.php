<?php

namespace App\Http\Requests\Trainer;

use App\Enums\ConversationReportReason;
use App\Http\Requests\BaseFormRequest;
use App\Models\ConversationReport;

// 트레이너 회원 대화 목록과 회원과 대화 열기 (회원 상세, 요청 상세 시트의 메시지)
class ConversationRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function store()
    {
        return [
            'center_user_id' => ['required', 'integer'],
        ];
    }

    // 대화 신고 사유
    public function report()
    {
        return [
            'reason' => ['required', 'string', ConversationReportReason::ruleIn()],
            'detail' => ['nullable', 'string', 'max:' . ConversationReport::DETAIL_MAX_LENGTH],
            'first_message_id' => ['nullable', 'required_with:last_message_id', 'integer'],
            'last_message_id' => ['nullable', 'required_with:first_message_id', 'integer'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
