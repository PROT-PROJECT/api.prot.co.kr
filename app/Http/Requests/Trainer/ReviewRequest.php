<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;
use App\Models\Review;

// 트레이너 리뷰 관리 (분류 탭, 태그 칩, 답글, 나만 보기)
class ReviewRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'tab' => ['nullable', 'in:waiting,replied,private'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    // 답글 등록과 고치기 (ReviewManageCard REPLY_MAX_LENGTH 500자)
    public function reply()
    {
        return [
            'reply' => ['required', 'string', 'max:' . Review::MAX_LENGTH],
        ];
    }

    public function updatePrivate()
    {
        return [
            'is_private' => ['required', 'boolean'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
