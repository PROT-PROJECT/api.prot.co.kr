<?php

namespace App\Traits;

use App\Enums\NoticeAudience;
use App\Enums\NoticeStatus;
use App\Enums\NoticeType;
use App\Models\Notice;
use Illuminate\Validation\Rule;

trait ValidatesNotices
{
    protected function noticeWriteRules(): array
    {
        return [
            'type' => ['required', NoticeType::ruleIn()],
            'title' => ['required', 'string', 'max:' . Notice::TITLE_MAX_LENGTH],
            'description' => ['required_unless:status,' . NoticeStatus::DRAFT, 'nullable', 'string'],
            'status' => ['required', Rule::in(NoticeStatus::getWritableValues())],
            'published_at' => [$this->needWhen('status', NoticeStatus::SCHEDULED), 'date'],
            'started_on' => ['nullable', 'date'],
            'ended_on' => ['nullable', 'date', 'after_or_equal:started_on'],
            'is_banner' => ['required', 'boolean'],
            'is_push' => ['required', 'boolean'],
            'audiences' => ['required', 'array', 'min:1'],
            'audiences.*' => ['required', NoticeAudience::ruleIn(), 'distinct'],
            'imgs' => ['nullable', 'array', 'max:' . Notice::MAX_IMG_COUNT],
            'imgs.*' => Rule::forEach(fn ($img) => $this->mediaRules($img)),
        ];
    }
}
