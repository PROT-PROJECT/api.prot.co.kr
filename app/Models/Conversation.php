<?php

namespace App\Models;

use App\Enums\AdminAccessTarget;
use App\Enums\CenterTrainerStatus;
use App\Enums\ConversationReportStatus;
use App\Enums\ConversationType;
use App\Enums\MessageType;
use App\Enums\NotificationType;
use App\Enums\PtBookingStatus;
use App\Events\MessageSent;
use App\Services\Notifier;
use App\Traits\FiltersByDays;
use App\Traits\HasAdminAssignee;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Facades\DB;

class Conversation extends BaseModel
{
    use FiltersByDays, HasAdminAssignee, HasFactory;

    const NOT_PARTICIPANT_MESSAGE = '참여하지 않은 대화입니다.';

    const CANNOT_SEND_MESSAGE = '대화할 수 없는 상대입니다.';
    const RESIGNED_TRAINER_MESSAGE = '퇴사한 트레이너에게는 메시지를 보낼 수 없습니다.';

    const UNASSIGNED_TRAINER_MESSAGE = '담당 트레이너에게만 메시지를 보낼 수 있습니다.';

    const UNASSIGNED_USER_MESSAGE = '담당 회원에게만 메시지를 보낼 수 있습니다.';

    const NOT_CENTER_TRAINER_MESSAGE = '지금 헬스장의 트레이너가 아닙니다.';

    const NOT_CENTER_USER_MESSAGE = '지금 헬스장의 회원이 아닙니다.';

    const UNLINKED_USER_MESSAGE = '앱에 연동되지 않은 회원입니다.';

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public static function open(Center $center, string $type, ?CenterUser $centerUser, ?Trainer $trainer): static
    {
        return DB::transaction(function () use ($center, $type, $centerUser, $trainer) {
            if ($trainer) {
                Trainer::withTrashed()->whereKey($trainer->id)->sharedLock()->first();
            }

            if ($centerUser) {
                CenterUser::withTrashed()->whereKey($centerUser->id)->lockForUpdate()->first();
            }

            Center::withTrashed()->whereKey($center->id)->lockForUpdate()->first();

            $attributes = [
                'center_id' => $center->id,
                'type' => $type,
                'center_user_id' => $centerUser?->id,
                'trainer_id' => $trainer?->id,
            ];

            return static::query()->where($attributes)->lockForUpdate()->first() ?? static::query()->create($attributes);
        });
    }

    public static function sendLessonNotice(Lesson $lesson, string $type): ?Message
    {
        $centerUser = $lesson->centerUser;

        if ($centerUser->user_id === null) {
            return null;
        }

        $hasNotice = Message::query()
            ->where('lesson_id', $lesson->id)
            ->where('type', $type)
            ->exists();

        if ($hasNotice) {
            return null;
        }

        $conversation = static::open($lesson->center, ConversationType::USER_TRAINER, $centerUser, $lesson->trainer);
        $message = $conversation->sendMessage($lesson->trainer, ['type' => $type, 'lesson_id' => $lesson->id]);

        $trainerName = "{$lesson->trainer->name} 트레이너";
        [$notificationType, $title, $body] = $type === MessageType::LESSON_ENDED
            ? [NotificationType::LESSON_ENDED, 'PT 수업이 끝났어요', "{$trainerName}와의 수업은 어땠나요?"]
            : [NotificationType::JOURNAL_WRITTEN, '수업일지가 도착했어요', "{$trainerName}가 수업일지를 보냈어요."];

        Notifier::send([$centerUser->user], $notificationType, $title, $body, $conversation);

        return $message;
    }

    public function isParticipant(User|Trainer|Owner $account): bool
    {
        if ($account instanceof Trainer) {
            // 퇴사한 트레이너는 지난 대화도 보거나 보낼 수 없다
            return in_array($this->type, ConversationType::forTrainer(), true) && $this->trainer_id === $account->id && !$this->isTrainerResigned();
        }

        if ($account instanceof Owner) {
            return in_array($this->type, ConversationType::forOwner(), true) && $this->center_id === $account->getCurrentCenter()?->id && $this->center->owner_id === $account->id;
        }

        return in_array($this->type, ConversationType::forUser(), true) && $this->centerUser->user_id === $account->id;
    }

    // 이 지점에 퇴사하지 않은 소속이 없다 (소속 행이 지워진 때 포함). 다시 입사하면 풀린다
    public function isTrainerResigned(): bool
    {
        return $this->trainer_id !== null && !CenterTrainer::query()->whereWorking($this->center_id, $this->trainer_id)->exists();
    }

    // 담당: TrainerUser::whereOngoing. 처음 신청한 회원은 수락 전까지 연결 행이 없어 대기 신청은 따로 본다
    public static function isAssigned(int $trainerId, int $centerUserId): bool
    {
        return TrainerUser::query()->where('trainer_id', $trainerId)->where('center_user_id', $centerUserId)->whereOngoing()->exists()
            || PtBooking::query()->where('trainer_id', $trainerId)->where('center_user_id', $centerUserId)->where('status', PtBookingStatus::PENDING)->exists();
    }

    // 대화를 열 수 있는지. 담당이 아니어도 이미 있는 대화는 지난 내용을 보게 연다
    public static function canEnter(int $trainerId, int $centerUserId): bool
    {
        return static::isAssigned($trainerId, $centerUserId)
            || static::query()->where('type', ConversationType::USER_TRAINER)->where('trainer_id', $trainerId)->where('center_user_id', $centerUserId)->exists();
    }

    // 담당이 아닌 회원과 트레이너의 대화는 읽기만 한다. 수업 안내 카드(sendLessonNotice)는 이 확인을 거치지 않는다
    public function isUnassigned(): bool
    {
        return $this->type === ConversationType::USER_TRAINER && !static::isAssigned($this->trainer_id, $this->center_user_id);
    }

    public function canSend(): bool
    {
        if ($this->center->trashed()) {
            return false;
        }

        if ($this->center_user_id !== null) {
            if ($this->centerUser->trashed() || $this->centerUser->user_id === null) {
                return false;
            }

            if (!User::query()->whereNotSuspended()->whereKey($this->centerUser->user_id)->exists()) {
                return false;
            }
        }

        if (in_array($this->type, ConversationType::forOwner(), true) && !Owner::query()->whereKey($this->center->owner_id)->exists()) {
            return false;
        }

        return $this->trainer_id === null || Trainer::query()->whereNotSuspended()->whereKey($this->trainer_id)->exists();
    }

    public function isBlockedByUser(): bool
    {
        return $this->type === ConversationType::USER_TRAINER && Block::query()
            ->where('user_id', $this->centerUser->user_id)
            ->where('trainer_id', $this->trainer_id)
            ->exists();
    }

    public function isBlockedByTrainer(): bool
    {
        return $this->type === ConversationType::USER_TRAINER && TrainerBlock::query()
            ->where('trainer_id', $this->trainer_id)
            ->where('user_id', $this->centerUser->user_id)
            ->exists();
    }

    public function paginateMessages(?int $perPage): LengthAwarePaginator
    {
        return $this->messages()
            ->with(['sender', 'lesson'])
            ->latest('id')
            ->paginate($perPage ?? 10);
    }

    public function sendMessageFrom(User|Trainer|Owner $sender, array $data): Message|string
    {
        if (!$this->isParticipant($sender)) {
            return self::NOT_PARTICIPANT_MESSAGE;
        }

        if (!$this->center->isUsable()) {
            return Center::UNUSABLE_MESSAGE;
        }

        if ($this->isBlockedByUser()) {
            return $sender instanceof Trainer ? '메시지를 보낼 수 없는 회원입니다.' : '차단한 트레이너에게는 메시지를 보낼 수 없습니다.';
        }

        if ($this->isBlockedByTrainer()) {
            return $sender instanceof Trainer ? '차단한 회원에게는 메시지를 보낼 수 없습니다.' : '메시지를 보낼 수 없는 트레이너입니다.';
        }

        if (!$this->canSend()) {
            return self::CANNOT_SEND_MESSAGE;
        }

        // 퇴사한 트레이너와의 대화는 대표와 회원이 지난 내용만 본다
        if (!$sender instanceof Trainer && $this->trainer_id !== null) {
            $status = CenterTrainer::query()->where('center_id', $this->center_id)->where('trainer_id', $this->trainer_id)->value('status');

            // 소속 행이 지워진 트레이너에게도 보내지 않는다
            if ($status === null) {
                return self::NOT_CENTER_TRAINER_MESSAGE;
            }

            if ($status === CenterTrainerStatus::RESIGNED) {
                return self::RESIGNED_TRAINER_MESSAGE;
            }
        }

        if ($this->isUnassigned()) {
            return $sender instanceof Trainer ? self::UNASSIGNED_USER_MESSAGE : self::UNASSIGNED_TRAINER_MESSAGE;
        }

        return $this->sendMessage($sender, $data);
    }

    public function sendMessage(User|Trainer|Owner $sender, array $data): Message
    {
        return DB::transaction(function () use ($sender, $data) {
            $type = $data['type'];
            $isLessonNotice = in_array($type, MessageType::getLessonNoticeTypes(), true);

            $message = $this->messages()->create([
                'sender_type' => $sender->getMorphClass(),
                'sender_id' => $sender->id,
                'type' => $type,
                'body' => $type === MessageType::TEXT ? $data['body'] : null,
                'lesson_id' => $isLessonNotice ? $data['lesson_id'] : null,
            ]);

            if ($type === MessageType::PHOTO) {
                $message->photoImg()->syncMedia($data['photo_img']);
            }

            if ($type === MessageType::FILE) {
                $message->attachmentFile()->syncMedia($data['attachment_file']);
            }

            if (!$isLessonNotice) {
                Notifier::send($this->getRecipients($sender), NotificationType::MESSAGE_RECEIVED, '', Message::PUSH_MESSAGE, $this);
            }

            MessageSent::dispatch($message);

            return $message;
        });
    }

    // $detail 은 신고자가 직접 적은 사유, $range 는 신고자가 고른 대화 구간의 처음과 끝 메시지 id 다 (트레이너앱)
    public function reportBy(User|Trainer $reporter, string $reason, ?string $detail = null, array $range = []): ?string
    {
        if (!$this->isParticipant($reporter)) {
            return self::NOT_PARTICIPANT_MESSAGE;
        }

        $reporterColumn = $reporter instanceof Trainer ? 'trainer_id' : 'user_id';

        return DB::transaction(function () use ($reporter, $reason, $detail, $range, $reporterColumn) {
            $lockedConversation = static::query()->lockForUpdate()->findOrFail($this->id);

            if ($this->reports()->pending()->where($reporterColumn, $reporter->id)->exists()) {
                return ConversationReport::ALREADY_REPORTED_MESSAGE;
            }

            $isNewCase = !$this->hasPendingReport();

            $rangeColumns = [];

            if ($range !== []) {
                // 구간의 끝은 이 대화의 메시지여야 한다. 남의 대화 메시지 id 로 시각을 읽지 못하게 한다
                $ends = $this->messages()->whereKey($range)->pluck('id');

                if ($ends->count() !== count(array_unique($range))) {
                    return ConversationReport::WRONG_RANGE_MESSAGE;
                }

                $messages = $this->messages()->whereBetween('id', [min($range), max($range)]);
                $rangeColumns = [
                    'range_started_at' => (clone $messages)->min('created_at'),
                    'range_ended_at' => (clone $messages)->max('created_at'),
                    'range_message_count' => $messages->count(),
                ];
            }

            // 직접 입력이 없으면 detail 칸을 쓰지 않는다. 배포 중 마이그레이션 전에도 예전 모양의 신고는 저장된다
            $this->reports()->create([$reporterColumn => $reporter->id, 'reason' => $reason, ...($detail === null ? [] : ['detail' => $detail]), ...$rangeColumns]);

            if ($isNewCase && $lockedConversation->assigned_admin_id !== null) {
                $lockedConversation->update(['assigned_admin_id' => null]);
            }

            return null;
        });
    }

    public function hasPendingReport(): bool
    {
        if (array_key_exists('pending_reports_count', $this->getAttributes())) {
            return $this->pending_reports_count > 0;
        }

        return $this->reports()->pending()->exists();
    }

    public function isOpenCase(): bool
    {
        return $this->hasPendingReport();
    }

    public function getClosedCaseAssignMessage(): string
    {
        return ConversationReport::NOTHING_TO_HANDLE_MESSAGE;
    }

    public function getAdminAccessTarget(): string
    {
        return AdminAccessTarget::CONVERSATION;
    }

    public function scopeWhereReportStatus(Builder $query, string $reportStatus): void
    {
        $pendingReports = fn (Builder $reportQuery) => $reportQuery->pending();

        match ($reportStatus) {
            ConversationReportStatus::PENDING => $query->whereHas('reports', $pendingReports),
            ConversationReportStatus::HANDLED => $query->whereHas('reports')->whereDoesntHave('reports', $pendingReports),
        };
    }

    public function getAccountChannelNames(): array
    {
        $userId = in_array($this->type, ConversationType::forUser(), true) ? $this->centerUser?->user_id : null;
        $trainerId = in_array($this->type, ConversationType::forTrainer(), true) ? $this->trainer_id : null;
        $ownerId = in_array($this->type, ConversationType::forOwner(), true) ? $this->center->owner_id : null;

        return collect([
            $userId === null ? null : "users.{$userId}",
            $trainerId === null ? null : "trainers.{$trainerId}",
            $ownerId === null ? null : "owners.{$ownerId}",
        ])->filter()->values()->all();
    }

    public function readBy(User|Trainer|Owner $reader): ?string
    {
        if (!$this->isParticipant($reader)) {
            return self::NOT_PARTICIPANT_MESSAGE;
        }

        $this->messages()
            ->unreadBy($reader)
            ->update(['read_at' => now()->format('Y-m-d H:i:s')]);

        return null;
    }

    private function getRecipients(User|Trainer|Owner $sender): array
    {
        return collect([$this->centerUser?->user, $this->trainer])
            ->filter()
            ->reject(fn (User|Trainer $account) => $account->is($sender))
            ->values()
            ->all();
    }

    public function scopeHavingMessagesLatestFirst(Builder $query): void
    {
        $query->has('messages')
            ->withMax('messages', 'id')
            ->orderByDesc('messages_max_id')
            ->orderByDesc($query->qualifyColumn('id'));
    }

    public function scopeWhereListedForUser(Builder $query, CenterUser $centerUser): void
    {
        $query->where($query->qualifyColumn('center_user_id'), $centerUser->id)
            ->whereIn($query->qualifyColumn('type'), ConversationType::forUser());
    }

    public function scopeWhereListedForTrainer(Builder $query, Trainer $trainer, int $centerId): void
    {
        $query->where($query->qualifyColumn('center_id'), $centerId)
            ->where($query->qualifyColumn('trainer_id'), $trainer->id)
            ->whereIn($query->qualifyColumn('type'), ConversationType::forTrainer());
    }

    public function scopeWithUnreadCount(Builder $query, User|Trainer|Owner $account): void
    {
        $query->withCount(['messages as unread_count' => fn (Builder $messageQuery) => $messageQuery->unreadBy($account)]);
    }

    public function scopeWhereHasUnreadFor(Builder $query, User|Trainer|Owner $account): void
    {
        $query->whereHas('messages', fn (Builder $messageQuery) => $messageQuery->unreadBy($account));
    }

    public function scopeWithBlockId(Builder $query, int $userId): void
    {
        $query->addSelect(['block_id' => Block::query()
            ->select('id')
            ->where('user_id', $userId)
            ->whereColumn('trainer_id', $query->qualifyColumn('trainer_id'))
            ->limit(1)]);
    }

    public function scopeWithTrainerBlockId(Builder $query, int $trainerId): void
    {
        $query->addSelect(['block_id' => TrainerBlock::query()
            ->select('trainer_blocks.id')
            ->join('center_users', 'center_users.user_id', '=', 'trainer_blocks.user_id')
            ->where('trainer_blocks.trainer_id', $trainerId)
            ->whereColumn('center_users.id', $query->qualifyColumn('center_user_id'))
            ->limit(1)]);
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    public function centerUser()
    {
        return $this->belongsTo(CenterUser::class)->withTrashed();
    }

    public function trainer()
    {
        return $this->belongsTo(Trainer::class)->withTrashed();
    }

    public function owner()
    {
        return $this->hasOneThrough(Owner::class, Center::class, 'id', 'id', 'center_id', 'owner_id')
            ->withTrashed()
            ->withTrashedParents();
    }

    public function reports()
    {
        return $this->hasMany(ConversationReport::class);
    }

    public function messages()
    {
        return $this->hasMany(Message::class);
    }

    public function latestMessage()
    {
        return $this->hasOne(Message::class)->latestOfMany('id');
    }
}
