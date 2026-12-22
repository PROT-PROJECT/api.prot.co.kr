<?php

namespace App\Http\Requests\Owner;

use App\Enums\NoticeStatus;
use App\Enums\NoticeType;
use App\Http\Requests\BaseFormRequest;
use App\Traits\ValidatesNotices;

// 대표 공지 이벤트 목록, 게시글 작성과 수정. 회원, 관리자는 NoticeRequest, 트레이너는 Trainer\NoticeRequest 를 쓴다
class NoticeRequest extends BaseFormRequest
{
    use ValidatesNotices;

    // 분류 탭(전체, 공지사항, 이벤트는 type, 임시저장은 status DRAFT), 제목 검색, 페이지 번호
    public function index()
    {
        return [
            'type' => ['nullable', NoticeType::ruleIn()],
            'status' => ['nullable', NoticeStatus::ruleIn()],
            'word' => ['nullable', 'string', 'max:500'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function store()
    {
        return $this->noticeWriteRules();
    }

    public function update()
    {
        return $this->noticeWriteRules();
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
