<?php

namespace App\Traits;

trait AutoOrder
{
    protected static function bootAutoOrder(): void
    {
        static::saving(function ($model) {
            $model->order ??= static::getNextOrder();
        });
    }

    public function isOrderDescending(): bool
    {
        return false;
    }

    public function scopeOrdered($query)
    {
        $direction = $this->isOrderDescending() ? 'desc' : 'asc';

        return $query->orderBy($this->qualifyColumn('order'), $direction)->orderBy($this->qualifyColumn('id'), $direction);
    }
}
