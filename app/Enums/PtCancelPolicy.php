<?php

namespace App\Enums;

use Carbon\Carbon;

final class PtCancelPolicy extends Enum
{
    const PREVIOUS_DAY = 'PREVIOUS_DAY';
    const HOURS_BEFORE = 'HOURS_BEFORE';
    const BEFORE_START = 'BEFORE_START';

    public static function getLabel($value)
    {
        $items = [
            self::PREVIOUS_DAY => '수업 전날 오후 11시 59분까지',
            self::HOURS_BEFORE => '수업 시작 N시간 전까지',
            self::BEFORE_START => '수업 시작 전까지',
        ];
        return $items[$value] ?? null;
    }

    public static function getCutoff(string $cancelPolicy, ?int $cancelHours, Carbon $scheduledStartedAt): Carbon
    {
        $startedAt = $scheduledStartedAt->copy();

        return match ($cancelPolicy) {
            self::PREVIOUS_DAY => $startedAt->startOfDay(),
            self::HOURS_BEFORE => $startedAt->subHours($cancelHours),
            self::BEFORE_START => $startedAt,
        };
    }

    public static function getDeadline(string $cancelPolicy, ?int $cancelHours, Carbon $scheduledStartedAt): Carbon
    {
        $cutoff = self::getCutoff($cancelPolicy, $cancelHours, $scheduledStartedAt);

        return $cancelPolicy === self::PREVIOUS_DAY ? $cutoff->subMinute() : $cutoff;
    }
}
