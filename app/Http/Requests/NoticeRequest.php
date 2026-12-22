<?php

namespace App\Http\Requests;

use App\Enums\NoticeStatus;
use App\Enums\NoticeType;
use App\Traits\ValidatesNotices;

// 회원 소식과 관리자 게시글 (isAdmin 분기). 트레이너는 Trainer\NoticeRequest, 대표는 Owner\NoticeRequest 를 쓴다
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

    // 대표 수정과 같다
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

    // 회원 소식, 트레이너 헬스장 소식 목록 (분류 탭, 상단 배너, 검색어, 무한 스크롤). 03 회원 홈 공지 2행도 type, per_page 로 부른다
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
