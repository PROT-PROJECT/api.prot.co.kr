<?php

namespace App\Traits;

trait AutoOrder
{
    protected static function bootAutoOrder(): void
    {
        // 등록·수정 저장 직전, order가 비어 있으면 자동 채번 — NULL 방지(MySQL strict=false에서 NULL→0 강제변환도 예방)
        static::saving(function ($model) {
            $model->order ??= static::getNextOrder();
        });
    }

    // 채번은 항상 최댓값 + 1 이고, 큰 값을 먼저 보여줄지는 모델 성격에 따라 정한다.
    // 새로 등록한 것이 위로 와야 하는 모델(게시판류)은 true 로 덮어쓴다. 기본은 작은 값이 먼저라 새 행이 맨 뒤에 온다
    public function isOrderDescending(): bool
    {
        return false;
    }

    // 목록 정렬은 이 스코프로 건다. 순서 위/아래(AdminUtilController)도 같은 방향을 본다.
    // 조인이 붙는 쿼리에서 모호해지지 않게 컬럼을 모델 테이블로 한정한다
    public function scopeOrdered($query)
    {
        $direction = $this->isOrderDescending() ? 'desc' : 'asc';

        return $query->orderBy($this->qualifyColumn('order'), $direction)->orderBy($this->qualifyColumn('id'), $direction);
    }
}
