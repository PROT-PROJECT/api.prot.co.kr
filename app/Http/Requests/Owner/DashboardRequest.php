<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\BaseFormRequest;

// 대표 웹 대시보드 (KPI 카드, 방금 작성된 수업 일지)
class DashboardRequest extends BaseFormRequest
{
    // 기간 버튼은 KPI 카드에만 건다. 둘 다 보내거나 둘 다 보내지 않는다 (보내지 않으면 이번달 1일 ~ 오늘, 정해야할것 03-A)
    public function index()
    {
        return [
            'started_at' => ['nullable', 'date', 'required_with:ended_at'],
            'ended_at' => ['nullable', 'date', 'required_with:started_at', 'after_or_equal:started_at'],
        ];
    }

    // 대시보드 카드는 per_page 4 로 부른다
    public function lessonJournals()
    {
        return self::pageRules();
    }

    public static function pageRules(): array
    {
        return [
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
