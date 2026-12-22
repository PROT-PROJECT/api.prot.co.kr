<?php

namespace App\Http\Requests;

use App\Models\TrainerCertificate;

// 관리자 자격증 (목록, 상세, 수정과 인증, 삭제). 자격증은 트레이너가 프로필 저장으로 만들어 등록이 없다
class TrainerCertificateRequest extends BaseFormRequest
{
    public function index()
    {
        if ($this->isAdmin) {
            return [
                'word' => ['nullable', 'string', 'max:500'],
                // 1 이면 인증한 자격증, 0 이면 인증 전 자격증
                'is_verified' => ['nullable', 'boolean'],
                'order_by' => ['nullable', 'in:id,acquired_year,created_at'],
                'order_direction' => ['nullable', 'in:asc,desc'],
                'per_page' => ['nullable', 'integer', 'min:1'],
            ];
        }

        return [];
    }

    // 인증 시각은 관리자만 채운다 (정해야할것 06-8)
    public function update()
    {
        if ($this->isAdmin) {
            return [
                'name' => ['required', 'string', 'max:' . TrainerCertificate::NAME_MAX_LENGTH],
                'issuer' => ['required', 'string', 'max:' . TrainerCertificate::ISSUER_MAX_LENGTH],
                // 트레이너앱 프로필 편집과 같이 올해까지다. 넘으면 트레이너가 그 값을 다시 보내 프로필을 저장하지 못한다
                'acquired_year' => ['required', 'integer', 'digits:4', 'max:' . now()->year],
                'verified_at' => ['nullable', 'date'],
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
