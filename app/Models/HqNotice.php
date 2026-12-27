<?php

namespace App\Models;

use App\Enums\NotificationType;
use App\Services\Notifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletes;

// 본사가 대표에게 보내는 공지. 센터 공지(Notice)와 달리 회원, 트레이너에게는 보이지 않는다
class HqNotice extends BaseModel
{
    use SoftDeletes;

    protected $guarded = ['id'];

    protected $casts = [
        'center_ids' => 'array',
        'starts_on' => 'date',
        'ends_on' => 'date',
        'notified_at' => 'datetime',
    ];

    // 게시 기간 안이고 이 지점이 대상인 공지
    public function scopeVisibleTo(Builder $query, Center $center): void
    {
        $today = today()->toDateString();
        $query->where(fn (Builder $q) => $q->whereNull('center_ids')->orWhereJsonContains('center_ids', $center->id))
            ->where(fn (Builder $q) => $q->whereNull('starts_on')->orWhereDate('starts_on', '<=', $today))
            ->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today));
    }

    // 게시 시작일이 된 공지의 알림을 한 번만 보낸다
    public function notifyOwners(): void
    {
        $claimed = static::query()->whereKey($this->id)->whereNull('notified_at')->update(['notified_at' => now()]);
        if ($claimed === 0) return;

        $message = mb_strlen($this->body) > 500 ? mb_substr($this->body, 0, 497) . '...' : $this->body;

        if ($this->center_ids === null) {
            Notifier::send(Owner::query()->get(), NotificationType::OWNER_HQ_NOTICE, $this->title, $message);

            return;
        }

        foreach (Center::query()->with('owner')->whereIn('id', $this->center_ids)->get() as $center) {
            Notifier::sendToOwner($center, NotificationType::OWNER_HQ_NOTICE, $this->title, $message);
        }
    }
}
