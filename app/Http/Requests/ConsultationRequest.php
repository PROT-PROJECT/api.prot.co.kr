<?php

namespace App\Http\Requests;

use App\Enums\ConsultationPurpose;
use App\Enums\ConsultationStatus;
use App\Http\Requests\Owner\ConsultationRequest as OwnerConsultationRequest;
use App\Models\Consultation;
use App\Utils\Regex;
use Illuminate\Validation\Rule;

// 회원 상담신청과 관리자 상담 신청 (isAdmin 분기). 대표는 Owner\ConsultationRequest 를 쓴다
class ConsultationRequest extends BaseFormRequest
{
    public function index()
    {
        if ($this->isAdmin) {
            return [
                'center_id' => ['nullable', 'integer'],
                ...OwnerConsultationRequest::filterRules(),
                'order_by' => ['nullable', 'in:id,visited_at,created_at,answered_at'],
                'order_direction' => ['nullable', 'in:asc,desc'],
                'per_page' => ['nullable', 'integer', 'min:1'],
            ];
        }

        return [];
    }

    /*
     * 센터, 명부 행, 상태는 받지 않는다 (서버가 지금 센터 명부 행과 PENDING 으로 정한다).
     * 시간 칸은 정각에 시작하는 1시간이라 분은 00 이어야 한다. 요청 사항은 화면 입력 이름 request 가 Laravel $request->request 와 부딪혀 description 으로 받는다
     */
    public function store()
    {
        return [
            'purpose' => ['required', ConsultationPurpose::ruleIn()],
            'visit_date' => ['required', 'date_format:Y-m-d'],
            'visit_time' => ['required', 'string', 'date_format:H:i', 'regex:' . Regex::ON_THE_HOUR],
            'description' => ['nullable', 'string', 'max:' . Consultation::DESCRIPTION_MAX_LENGTH],
        ];
    }

    // 데이터를 바로잡는 수정이라 시간 겹침과 상담 시간은 보지 않는다
    public function update()
    {
        if ($this->isAdmin) {
            return [
                'purpose' => ['required', ConsultationPurpose::ruleIn()],
                'visited_at' => ['required', 'date'],
                'description' => ['nullable', 'string', 'max:' . Consultation::DESCRIPTION_MAX_LENGTH],
                'status' => ['required', ConsultationStatus::ruleIn()],
                // 반려는 대표 반려와 같이 사유가 있어야 한다. 대표 상담 패널이 반려 사유 줄을 그린다
                'reject_reason' => [
                    Rule::requiredIf(fn () => $this->status === ConsultationStatus::REJECTED),
                    'nullable',
                    'string',
                    'max:' . Consultation::REJECT_REASON_MAX_LENGTH,
                ],
            ];
        }

        return [];
    }

    public function destroy()
    {
        if ($this->isAdmin) {
            return [
                'ids' => ['required', 'array'],
                'ids.*' => ['required', 'integer'],
            ];
        }

        return [];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
