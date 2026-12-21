<?php

namespace App\Http\Requests;

use App\Enums\InquiryStatus;
use App\Enums\InquiryType;
use App\Models\Admin;
use App\Models\AdminAccessLog;
use App\Models\Inquiry;
use App\Traits\ValidatesLocation;
use Illuminate\Validation\Rule;

class InquiryRequest extends BaseFormRequest
{
    use ValidatesLocation;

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

    public function update()
    {
        if ($this->isAdmin) {
            return [
                'type' => ['required', InquiryType::ruleIn()],
                'title' => ['required', 'string', 'max:' . Inquiry::TITLE_MAX_LENGTH],
                'description' => ['required', 'string', 'max:' . Inquiry::DESCRIPTION_MAX_LENGTH],
                'answer' => ['nullable', 'string', 'max:' . Inquiry::ANSWER_MAX_LENGTH],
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
            'reason' => ['required', 'string', 'max:' . AdminAccessLog::REASON_MAX_LENGTH],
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
}
