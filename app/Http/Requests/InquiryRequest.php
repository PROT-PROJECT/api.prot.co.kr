<?php

namespace App\Http\Requests;

use App\Enums\AdminAccessPurpose;
use App\Enums\InquiryStatus;
use App\Enums\InquiryType;
use App\Models\Admin;
use App\Models\AdminAccessLog;
use App\Models\Inquiry;
use App\Traits\ValidatesLocation;
use Illuminate\Validation\Rule;

// 회원 문의/건의, 문의내역과 관리자 문의 (isAdmin 분기). 대표는 Owner\InquiryRequest 를 쓴다
class InquiryRequest extends BaseFormRequest
{
    use ValidatesLocation;

    // 문의할 헬스장 목록 (헬스장변경 시트). 위치가 오면 거리를 계산한다 (02 센터 목록과 같은 규칙)
    public function centers()
    {
        return self::locationRules();
    }

    public function index()
    {
        if ($this->isAdmin) {
            return [
                'center_id' => ['nullable', 'integer'],
                'type' => ['nullable', InquiryType::ruleIn()],
                'status' => ['nullable', InquiryStatus::ruleIn()],
                'is_anonymous' => ['nullable', 'boolean'],
                'assignee' => ['nullable', Rule::in([Admin::ASSIGNEE_ME, Admin::ASSIGNEE_NONE])],
                'word' => ['nullable', 'string', 'max:500'],
                'started_at' => ['nullable', 'date'],
                'ended_at' => ['nullable', 'date', 'after_or_equal:started_at'],
                'order_by' => ['nullable', 'in:id,created_at,answered_at'],
                'order_direction' => ['nullable', 'in:asc,desc'],
                'per_page' => ['nullable', 'integer', 'min:1'],
            ];
        }

        return [
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /*
     * 센터는 헬스장변경 시트에서 고른 센터이고, 그 센터의 이어진 명부 행은 서버가 찾는다 (명부 행, 답변, 답변 시각은 받지 않는다).
     * 익명 여부는 FormData 로 1, 0 을 보낸다 (true, false 글자는 boolean 규칙을 통과하지 못한다). 사진은 새로 올리는 이미지 파일만 받는다
     */
    public function store()
    {
        return [
            'center_id' => ['required', 'integer'],
            'type' => ['required', InquiryType::ruleIn()],
            'title' => ['required', 'string', 'max:' . Inquiry::TITLE_MAX_LENGTH],
            'description' => ['required', 'string', 'max:' . Inquiry::DESCRIPTION_MAX_LENGTH],
            'is_anonymous' => ['nullable', 'boolean'],
            'photo_imgs' => ['nullable', 'array', 'max:' . Inquiry::MAX_PHOTO_COUNT],
            'photo_imgs.*' => Rule::forEach(fn ($photoImg) => static::imageFileRules('required', $photoImg)),
        ];
    }

    // 관리자 수정. 답변을 채우거나 비우면 답변 시각이 같이 바뀐다 (Admin\InquiryController::update). 센터, 명부 행, 익명 여부는 받지 않는다 (정해야할것 00-20)
    public function update()
    {
        if ($this->isAdmin) {
            return [
                'type' => ['required', InquiryType::ruleIn()],
                'title' => ['sometimes', 'required', 'string', 'max:' . Inquiry::TITLE_MAX_LENGTH],
                'description' => ['sometimes', 'required', 'string', 'max:' . Inquiry::DESCRIPTION_MAX_LENGTH],
                'answer' => ['sometimes', 'nullable', 'string', 'max:' . Inquiry::ANSWER_MAX_LENGTH],
            ];
        }

        return [];
    }

    public function assign()
    {
        return [
            'admin_id' => ['required', 'integer'],
        ];
    }

    public function original()
    {
        return [
            'purpose' => ['required', AdminAccessPurpose::ruleIn()],
            // 한 줄
            'reason' => ['required', 'string', 'max:' . AdminAccessLog::REASON_MAX_LENGTH, 'not_regex:/[\p{Cc}\p{Zl}\p{Zp}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u'],
        ];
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

    public function attributes(): array
    {
        return ['purpose' => '열람 목적'];
    }
}
