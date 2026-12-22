<?php

namespace App\Http\Requests\Owner;

use App\Enums\InquiryStatus;
use App\Http\Requests\BaseFormRequest;
use App\Models\Inquiry;

// 대표 헬스장 문의 내역 패널 (목록, 미응답 칩 건수, 문의 상세)과 답변 전송. 회원, 관리자는 InquiryRequest 를 쓴다
class InquiryRequest extends BaseFormRequest
{
    // 전체 칩은 status 없이, 미응답 칩은 status PENDING 으로 부른다. 대시보드 문의 카드(03)는 per_page 5 다
    public function index()
    {
        return [
            'status' => ['nullable', InquiryStatus::ruleIn()],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    // 공백만 쓴 답변은 TrimStrings 미들웨어가 비워 required 에 걸린다 (답변 전송 버튼이 답변을 쓰기 전에는 눌리지 않는 것과 같다)
    public function answer()
    {
        return [
            'answer' => ['required', 'string', 'max:' . Inquiry::ANSWER_MAX_LENGTH],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
