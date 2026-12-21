<?php

namespace App\Http\Requests;

use App\Enums\NoticeStatus;
use App\Enums\NoticeType;
use App\Traits\ValidatesNotices;

class NoticeRequest extends BaseFormRequest
{
    use ValidatesNotices;

    public function index()
    {
        if ($this->isAdmin) {
            return [
                'center_id' => ['nullable', 'integer'],
                'type' => ['nullable', NoticeType::ruleIn()],
                'status' => ['nullable', NoticeStatus::ruleIn()],
                'word' => ['nullable', 'string', 'max:500'],
                'started_at' => ['nullable', 'date'],
                'ended_at' => ['nullable', 'date', 'after_or_equal:started_at'],
                'order_by' => ['nullable', 'in:id,title,published_at,created_at'],
                'order_direction' => ['nullable', 'in:asc,desc'],
                'per_page' => ['nullable', 'integer', 'min:1'],
            ];
        }

        return self::appIndexRules();
    }

    public function update()
    {
        if ($this->isAdmin) {
            return $this->noticeWriteRules();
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

    public static function appIndexRules(): array
    {
        return [
            'type' => ['nullable', NoticeType::ruleIn()],
            'is_banner' => ['nullable', 'boolean'],
            'word' => ['nullable', 'string', 'max:500'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
