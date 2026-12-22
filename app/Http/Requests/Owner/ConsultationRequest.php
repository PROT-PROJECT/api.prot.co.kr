<?php

namespace App\Http\Requests\Owner;

use App\Enums\ConsultationPurpose;
use App\Enums\ConsultationStatus;
use App\Http\Requests\BaseFormRequest;
use App\Models\Consultation;

// 대표 회원 상담 신청 내역 (목록, 분류 탭 건수, 캘린더)과 확인 패널 반려. 회원, 관리자는 ConsultationRequest 를 쓴다
class ConsultationRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            ...self::filterRules(),
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    // 분류 탭 건수는 탭(상태, 방문 목적)마다 세어서 status, purpose 를 받지 않는다
    public function counts()
    {
        return collect(self::filterRules())->only(['word', 'started_at', 'ended_at'])->all();
    }

    // 캘린더의 기간은 방문 일시(visited_at) 기준이다 (목록의 기간은 신청일)
    public function calendar()
    {
        return [
            ...self::filterRules(),
            'started_at' => ['required', 'date'],
            'ended_at' => ['required', 'date', 'after_or_equal:started_at'],
        ];
    }

    // 공백만 쓴 사유는 TrimStrings 미들웨어가 비워 required 에 걸린다
    public function reject()
    {
        return [
            'reject_reason' => ['required', 'string', 'max:' . Consultation::REJECT_REASON_MAX_LENGTH],
        ];
    }

    // 목록 거르기 (분류 탭, 검색칸, 기간 버튼). 기간은 신청일(created_at) 기준이고 끝 날짜는 그날 23:59:59 까지다 (정해야할것 05-6). 관리자 목록도 같은 규칙이다
    public static function filterRules(): array
    {
        return [
            'status' => ['nullable', ConsultationStatus::ruleIn()],
            'purpose' => ['nullable', ConsultationPurpose::ruleIn()],
            'word' => ['nullable', 'string', 'max:500'],
            'started_at' => ['nullable', 'date'],
            'ended_at' => ['nullable', 'date', 'after_or_equal:started_at'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
