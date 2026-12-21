<?php

namespace App\Traits;

use Carbon\Carbon;

trait TracksPausedTime
{
    public function pause(): void
    {
        $this->update(['paused_at' => now()->format('Y-m-d H:i:s')]);
    }

    public function resume(): void
    {
        if ($this->paused_at === null) {
            return;
        }

        $this->update($this->getResumedAttributes());
    }

    public function getResumedAttributes(): array
    {
        if ($this->paused_at === null) {
            return [];
        }

        return [
            'paused_at' => null,
            'paused_seconds' => $this->paused_seconds + $this->getSecondsSince($this->paused_at, now()),
        ];
    }

    public function getClearedPauseAttributes(): array
    {
        return ['paused_at' => null, 'paused_seconds' => 0];
    }

    protected function countElapsedSeconds(): int
    {
        $countedUntil = $this->paused_at ?? $this->ended_at ?? now();

        return max(0, $this->getSecondsSince($this->started_at, $countedUntil) - $this->paused_seconds);
    }

    private function getSecondsSince($from, $to): int
    {
        return max(0, (int) Carbon::parse($from)->diffInSeconds(Carbon::parse($to), false));
    }
}
