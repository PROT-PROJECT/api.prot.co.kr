<?php

namespace Tests\Models;

use App\Models\BaseModel;

/*
 * 알림 테스트 전용 모델. 표가 있는 모델을 만들지 않고 알림이 가리키는 행으로 쓴다 (공지 알림 테스트의 공지 자리).
 * Notifier 는 가리키는 행의 morph 이름과 id 만 읽어 표 없이 id 만 채워 쓴다.
 * AppServiceProvider 가 enforceMorphMap 이라 쓰는 테스트가 MORPH_TYPE 으로 morph 이름을 먼저 등록한다 (NotificationsTest setUp)
 */
class NotifiableItem extends BaseModel
{
    const MORPH_TYPE = 'notifiable_item';

    public static function withId(int $id): static
    {
        return (new static())->forceFill(['id' => $id]);
    }
}
