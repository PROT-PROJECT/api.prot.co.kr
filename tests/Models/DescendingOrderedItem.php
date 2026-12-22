<?php

namespace Tests\Models;

// OrderedItem 과 같은 표를 쓰고 큰 값이 먼저인 모델 (새로 등록한 것이 위로 오는 게시판류)
class DescendingOrderedItem extends OrderedItem
{
    public function isOrderDescending(): bool
    {
        return true;
    }
}
