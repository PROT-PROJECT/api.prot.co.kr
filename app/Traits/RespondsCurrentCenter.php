<?php

namespace App\Traits;

use App\Http\Resources\CenterResource;
use App\Models\Owner;

/*
 * 계정 응답(UserResource, TrainerResource, OwnerResource)의 지금 센터 칸 center_id, center.
 * 본인 응답은 화면이 보낸 센터를 쓸 수 있으면 그 센터, 아니면 저장된 지금 센터다 (00 공통 규칙 지금 센터, HasCurrentCenter::getRespondedCenterId).
 * 앱과 대표 웹은 저장된 내 정보를 이 값으로 맞추고 이 값을 다시 보낸다
 */
trait RespondsCurrentCenter
{
    protected function getCurrentCenterFields(): array
    {
        return [
            'center_id' => $this->getRespondedCenterId(),
            // 불러 둔 관계(저장된 지금 센터)가 비어 있어도 화면이 보낸 센터를 돌려줄 수 있어 whenLoaded 대신 when 으로 그린다
            'center' => $this->when($this->resource->relationLoaded('center'), fn () => CenterResource::make($this->getRespondedCenter())),
            // 이용요금 결제가 끝나 지금 이용할 수 없는 지금 센터. 회원, 트레이너의 본인 응답에만 넣고, 이때 center_id 와 center 는 null 이다.
            // 앱이 이 이름으로 이용이 끝났다고 알리고 다른 센터를 고르게 한다 (고객 답 12-14)
            'unavailable_center' => $this->when(
                !$this->resource instanceof Owner && $this->resource->is(auth()->user()),
                fn () => $this->getUnavailableCenter()?->only(['id', 'name']),
            ),
        ];
    }
}
