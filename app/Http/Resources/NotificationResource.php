<?php

namespace App\Http\Resources;

use App\Enums\NotificationType;
use App\Models\Notification;
use App\Utils\AuthUtils;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Notification */
class NotificationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $appPath = AuthUtils::getAppPath(Relation::getMorphedModel($this->account_type));
        // 가리키는 행의 값으로 주소나 센터를 만드는 알림만 그 행을 넘긴다 (목록은 Notification::getPageOf 가 그 행을 같이 받아 둔다)
        $notifiable = NotificationType::readsNotifiable($this->type, $appPath) ? $this->notifiable : null;
        $url = NotificationType::getUrl($this->type, $appPath, $this->notifiable_type, $this->notifiable_id, $notifiable);

        return [
            'id' => $this->id,
            'type' => $this->type,
            'title' => $this->title,
            'message' => $this->message,
            'read_at' => $this->read_at,
            'created_at' => $this->created_at,
            // 카드 아이콘(PT 는 일정, 공지와 이벤트는 종)을 프론트가 고른다. 분류가 없는 종류는 null
            'category' => NotificationType::getCategory($this->type),
            // 카드를 누르면 갈 앱 주소 (푸시와 같다). 갈 곳이 없는 알림은 null 이고 카드를 눌러도 이동하지 않는다
            'url' => $url,
            'handle_status' => $this->when($request->is('api/owner/*'), fn () => $this->getHandleStatus()),
            // 그 화면이 트레이너의 지금 센터만 여는 화면이면 그 센터 (NotificationType::getCenterId). 지금 센터가 다르면 앱이 이 센터로 고른 뒤 연다. 아니면 null
            // 받는 계정(account)은 목록(Notification::getPageOf)이 붙여 둔다
            'center_id' => NotificationType::getCenterId($this->type, $appPath, $url, $notifiable, $this->account, $this->notifiable_id),
        ];
    }
}
