<?php

namespace Tests\Models;

class DescendingOrderedItem extends OrderedItem
{
    public function isOrderDescending(): bool
    {
        return true;
    }
}
