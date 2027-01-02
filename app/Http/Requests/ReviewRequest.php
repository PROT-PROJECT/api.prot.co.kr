<?php

namespace App\Http\Requests;

use App\Models\Review;

class ReviewRequest extends BaseFormRequest
{
    public function index()
    {
        if ($this->isAdmin) {
            return [
                'center_id' => ['nullable', 'integer'],
                'trainer_id' => ['nullable', 'integer'],
                'is_private' => ['nullable', 'boolean'],
                'is_reported' => ['nullable', 'boolean'],
                'word' => ['nullable', 'string', 'max:500'],
                // 쓴 날(created_at) 기준. 끝 날짜는 그날 23:59:59 까지다
                'started_at' => ['nullable', 'date'],
                'ended_at' => ['nullable', 'date', 'after_or_equal:started_at'],
                'order_by' => ['nullable', 'in:id,report_count,created_at'],
                'order_direction' => ['nullable', 'in:asc,desc'],
                'per_page' => ['nullable', 'integer', 'min:1'],
            ];
        }

        return [
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function update()
    {
        if ($this->isAdmin) {
            // 이미 나만 보기인 후기를 관리자 비공개로 확정할 때는 내용을 보내지 않는다
            if ($this->boolean('hidden_by_admin')) {
                return ['hidden_by_admin' => ['boolean']];
            }

            return [
                'content' => ['required', 'string', 'max:' . Review::MAX_LENGTH],
                'reply' => ['nullable', 'string', 'max:' . Review::MAX_LENGTH],
                'is_private' => ['required', 'boolean'],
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
