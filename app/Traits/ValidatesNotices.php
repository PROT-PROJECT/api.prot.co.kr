<?php

namespace App\Traits;

use App\Enums\NoticeAudience;
use App\Enums\NoticeStatus;
use App\Enums\NoticeType;
use App\Models\Notice;
use Illuminate\Validation\Rule;

// 공지, 이벤트 저장 (대표 작성, 수정 Owner\NoticeRequest, 관리자 수정 NoticeRequest)이 같이 쓰는 검증 규칙
trait ValidatesNotices
{
    /*
     * 게시 상태(status)는 작성 화면 선택지 세 개(게시중, 예약, 임시저장)만 받는다. 예약이면 발행 시각이 있어야 하고, 지금 이후인지는 저장할 때 본다 (Notice::saveFrom).
     * 임시저장은 본문을 비워도 된다. 센터, 작성자는 받지 않는다. imgs 는 새 이미지 파일과 남길 이미지 {id, name, url} 의 배열이다
     */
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
