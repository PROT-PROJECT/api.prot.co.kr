<?php

namespace App\Traits;

use Carbon\Carbon;

/*
 * 일시정지한 시간을 빼고 재는 시간 (회원 운동 Workout 의 운동 시간, 트레이너 수업 Lesson 의 수업 시간).
 * 쓰는 모델은 started_at, ended_at, paused_at(멈춘 동안만 채운다), paused_seconds(지금까지 멈춘 시간의 합, 초) 칸을 가진다.
 * 멈춘 동안은 paused_at 을 채우고, 다시 시작하면 멈춘 시간을 paused_seconds 에 더한다
 */
trait TracksPausedTime
{
    // 일시정지. 부르는 쪽이 진행 중이고 멈추지 않았는지 확인한다
    public function pause(): void
    {
        $this->update(['paused_at' => now()->format('Y-m-d H:i:s')]);
    }

    // 다시 시작. 멈춘 시간을 합에 더한다. 멈추지 않았으면 바꾸지 않는다 (세트 완료와 종료도 부른다)
    public function resume(): void
    {
        if ($this->paused_at === null) {
            return;
        }

        $this->update($this->getResumedAttributes());
    }

    /*
     * 다시 시작할 때 바꿀 값: 멈춘 시간을 합에 더하고 멈춘 시각을 비운다. 멈추지 않았으면 빈 배열이다.
     * 저장하지 않고 값만 돌려줘서, 관리자 수업 수정처럼 다른 값과 같이 확인한 뒤 저장하는 곳이 fill 로 쓴다
     */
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

    // 멈춘 시간을 처음으로 비우는 값 (다시 시작한 수업, 트레이너가 실제 시각을 넣은 수업)
    public function getClearedPauseAttributes(): array
    {
        return ['paused_at' => null, 'paused_seconds' => 0];
    }

    /*
     * 시작부터 끝(진행 중이면 지금)까지에서 멈춘 시간을 뺀 초. 멈춘 중이면 멈춘 시각에서 시간이 서 있다.
     * 부르는 쪽이 started_at 이 있는지 확인한다
     */
    protected function countElapsedSeconds(): int
    {
        $countedUntil = $this->paused_at ?? $this->ended_at ?? now();

        return max(0, $this->getSecondsSince($this->started_at, $countedUntil) - $this->paused_seconds);
    }

    // from 부터 to 까지 초. 시계가 거꾸로 가도 0 보다 작지 않다 (false: 앞뒤를 바꿔 양수로 만들지 않는다)
    private function getSecondsSince($from, $to): int
    {
        return max(0, (int) Carbon::parse($from)->diffInSeconds(Carbon::parse($to), false));
    }
}
