<?php

namespace App\Http\Resources;

use App\Enums\NotificationType;
use App\Models\Notification;
use App\Utils\AuthUtils;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class NotificationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $appPath = AuthUtils::getAppPath(Relation::getMorphedModel($this->account_type));
        $notifiable = NotificationType::readsNotifiable($this->type, $appPath) ? $this->notifiable : null;
        $url = NotificationType::getUrl($this->type, $appPath, $this->notifiable_type, $this->notifiable_id, $notifiable);

        return [
            'id' => $this->id,
            'type' => $this->type,
            'title' => $this->title,
            'message' => $this->message,
            'read_at' => $this->read_at,
            'created_at' => $this->created_at,
            'category' => NotificationType::getCategory($this->type),
            'url' => $url,
            'center_id' => NotificationType::getCenterId($this->type, $appPath, $url, $notifiable, $this->account),
        ];
    }
}
