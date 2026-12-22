<?php

namespace App\Traits;

use Illuminate\Support\Facades\Cache;

/**
 * 조회수(view_count)를 세는 글. 모델에 이 트레이트를 쓰고 표에 view_count 칸을 둔다.
 * 같은 IP 가 같은 글을 보면 하루에 한 번만 센다 (777타이어 사용자 사이트와 같은 기준. 자정이 지나면 다시 센다).
 * 본 IP 는 서버 캐시에만 기억하고 브라우저 저장소는 쓰지 않는다. 같은 공유기를 쓰는 여러 사람은 한 번으로 센다.
 * 상세 조회 API 에서 세면 서버에서 그리는 화면과 검색 봇의 조회까지 세게 되므로, 따로 된 조회수 API 에서 부른다.
 */
trait HasViewCount
{
    public function countView(string $ip): void
    {
        // 날짜를 키에 넣어 자정이 지나면 다시 센다. 다른 표의 글과 번호가 겹치지 않게 표 이름도 넣는다
        $key = implode(':', ['site-view', $this->getTable(), $this->getKey(), $ip, today()->toDateString()]);

        // 그날 처음 본 것일 때만 키가 들어간다. 키는 하루 뒤에 만료된다
        if (Cache::add($key, 1, now()->addDay())) {
            // 조회수만 올리고 수정일(updated_at)은 그대로 둔다. 모델의 increment 는 updated_at 도 같이 고친다
            static::withoutTimestamps(fn () => $this->increment('view_count'));
        }
    }
}
