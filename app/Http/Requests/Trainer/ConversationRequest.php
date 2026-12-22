<?php

namespace App\Http\Requests\Trainer;

use App\Enums\ConversationReportReason;
use App\Http\Requests\BaseFormRequest;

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
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
