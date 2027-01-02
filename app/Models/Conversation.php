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

/*
 * 대화방 (12). 회원과 트레이너, 대표와 회원, 대표와 트레이너 대화가 있고 같은 조합은 한 행이다.
 * 대표 쪽은 사람이 아니라 센터로 가리키고(센터의 대표), 회원 쪽은 명부 행으로 가리킨다
 */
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

    /*
     * 대화를 연다. 같은 조합이 있으면 그 대화를 돌려주고 없으면 만든다 (세 역할의 대화 열기와 08 수업 종료의 후기 요청이 같이 부른다).
     * 조합에 nullable 칸이 있어 unique 제약으로 막을 수 없어서, 센터 행을 잡은 뒤 찾고 만들어 같은 대화가 동시에 두 개 생기지 않게 한다 (00 공통 규칙 동시 요청).
     * 대화를 찾는 조회도 잠그는 조회로 한다. 08 수업 종료처럼 바깥 트랜잭션에서 앞서 읽은 뒤 부르면 MySQL REPEATABLE READ 의 잠그지 않는 조회는
     * 트랜잭션 처음의 스냅샷을 읽어, 센터 잠금을 기다리는 사이 다른 요청이 만든 대화를 보지 못하고 같은 대화를 하나 더 만든다.
     * 잠그는 순서는 트레이너, 명부 행, 센터다 (07 예약 신청, 수락과 같다). 대화를 넣을 때 외래 키 검사가 트레이너, 명부 행에 거는 잠금이
     * 센터 잠금 뒤에 오면 같은 회원의 체크인, 예약 수락과 반대 순서가 되고 MySQL 이 교착으로 한쪽을 되돌린다. 트레이너는 공유 잠금이라 같은 트레이너와의 다른 대화 열기를 막지 않는다
     */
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

    /*
     * 수업 안내 카드 (회원앱 "오늘 PT를 마쳤어요", "수업일지가 도착했어요"). 회원과 트레이너 대화를 열고(없으면 만든다) 수업 트레이너가 보낸 $type 메시지를 만든다.
     * $type 은 MessageType::getLessonNoticeTypes() 중 하나다. 수업 종료(LESSON_ENDED)는 08 수업 종료가, 수업일지 도착(JOURNAL_ARRIVED)은 수업일지 첫 작성완료가 부른다.
     * 메시지 푸시 대신 회원에게 수업 종료(LESSON_ENDED), 수업일지 도착(JOURNAL_WRITTEN) 알림이 가고, 알림 카드와 푸시를 누르면 이 대화로 간다
     * (Figma 푸시 · PT 수업 종료 1:5744, 푸시 · 수업일지 도착 1:6587, 알림_회원 1:6366. 트레이너앱 메모 "수업종료 or 수업일지 보내면 푸쉬, 누르면 해당 트레이너 메시지로 이동").
     * 차단과 상관없이 들어간다 (정해야할것 12-D). 명부 행이 앱 계정과 이어져 있지 않으면 받을 사람이 없어 만들지 않고 null 이다.
     * 탈퇴한 회원은 명부 행 user_id 가 남아 만든다 (정해야할것 08-H).
     * 같은 수업에 같은 종류 카드가 이미 있으면 만들지 않고 null 이다 (관리자가 끝난 수업을 진행 중으로 되돌린 뒤 트레이너가 다시 끝낸 경우, 관리자가 지운 일지를 다시 작성완료한 경우).
     * 부르는 곳(Trainer\LessonController::end, Trainer\LessonJournalController::update)이 수업 행을 lockForUpdate 로 잡은 트랜잭션 안에서 불러, 같은 수업의 두 요청이 이 확인을 함께 지나가지 않는다
     */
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

        // 알림 문구는 알림_회원(1:6366) 카드 문구다. 푸시도 같은 문구로 간다
        $trainerName = "{$lesson->trainer->name} 트레이너";
        [$notificationType, $title, $body] = $type === MessageType::LESSON_ENDED
            ? [NotificationType::LESSON_ENDED, 'PT 수업이 끝났어요', "{$trainerName}와의 수업은 어땠나요?"]
            : [NotificationType::JOURNAL_WRITTEN, '수업일지가 도착했어요', "{$trainerName}가 수업일지를 보냈어요."];

        // 탈퇴한 회원(user soft delete)은 알림 잡이 뺀다
        Notifier::send([$centerUser->user], $notificationType, $title, $body, $conversation);

        return $message;
    }

    /*
     * 이 대화에 참여한 계정인지 (보기, 읽음, 보내기 전에 확인한다). 회원, 트레이너, 대표는 계정 표가 달라 id 가 같아도 다른 사람이다
     *   회원: 명부 행이 내 계정과 이어져 있고 회원과 트레이너, 대표와 회원 대화
     *   트레이너: 대화 트레이너가 나이고 회원과 트레이너, 대표와 트레이너 대화
     *   대표: 대화 센터가 내 지금 센터(화면이 보낸 센터)이고 그 센터 대표가 나이고 대표와 회원, 대표와 트레이너 대화
     */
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

    // 회원과 트레이너 대화에서 회원이 이 트레이너를 차단했는지. 차단한 동안 두 쪽 모두 보낼 수 없다 (정해야할것 12-D)
    public function isBlockedByUser(): bool
    {
        return $this->type === ConversationType::USER_TRAINER && Block::query()
            ->where('user_id', $this->centerUser->user_id)
            ->where('trainer_id', $this->trainer_id)
            ->exists();
    }

    // 회원과 트레이너 대화에서 트레이너가 이 회원 계정을 차단했는지 (사용자 지시 12-02). 회원이 한 차단과 같이 두 쪽 모두 보낼 수 없다
    public function isBlockedByTrainer(): bool
    {
        return $this->type === ConversationType::USER_TRAINER && TrainerBlock::query()
            ->where('trainer_id', $this->trainer_id)
            ->where('user_id', $this->centerUser->user_id)
            ->exists();
    }

    // 메시지 목록 한 페이지, 최신순 (회원, 트레이너, 대표 메시지 목록). 보낸 사람과 수업 안내 카드의 수업(회차)을 같이 싣는다
    public function paginateMessages(?int $perPage): LengthAwarePaginator
    {
        return $this->messages()
            ->with(['sender', 'lesson'])
            ->latest('id')
            ->paginate($perPage ?? 10);
    }

    /*
     * 참여 확인, 이용할 수 있는 센터인지, 차단 확인, 보낼 수 있는 상대인지 확인한 뒤 메시지를 보낸다 (회원, 트레이너, 대표 보내기). 보낼 수 없으면 그 문구를 돌려준다.
     * 차단은 회원과 트레이너 대화에만 있고, 차단한 쪽과 차단된 쪽이 받는 문구가 다르다. 차단된 쪽에는 차단했다고 알리지 않는다
     */
    public function sendMessageFrom(User|Trainer|Owner $sender, array $data): Message|string
    {
        if (!$this->isParticipant($sender)) {
            return self::NOT_PARTICIPANT_MESSAGE;
        }

        // 이용요금 결제가 끝난 센터의 대화는 보기만 한다 (고객 답 12-14)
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

    /*
     * 메시지를 보낸다. $data 는 type 과 그 종류의 내용(TEXT body, PHOTO photo_img, FILE attachment_file, 수업 안내 카드 lesson_id)이다.
     * 받는 회원, 트레이너에게 메시지 푸시(MESSAGE_RECEIVED)를 보낸다. 대표 웹에는 받는 화면이 없어 대표에게는 보내지 않는다.
     * 수업 안내 카드는 sendLessonNotice 가 수업 종료, 수업일지 도착 알림을 따로 보내 메시지 푸시를 보내지 않는다.
     * 수업 안내 카드를 포함해 모든 메시지는 참여한 계정의 웹소켓 채널로 새 메시지를 알린다 (MessageSent. 대표에게도 보낸다).
     * 확인 없이 보내므로 요청으로 보내는 곳은 sendMessageFrom 을 쓴다 (수업 안내 카드는 차단과 상관없이 들어간다)
     */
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

            // 웹소켓으로 새 메시지를 알린다. 커밋된 뒤에 보내고, 보내지 못해도 메시지 저장은 실패로 돌리지 않는다 (MessageSent)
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

    // 참여한 계정의 실시간 채널 이름 (회원 users.{회원 계정 id}, 트레이너 trainers.{id}, 대표 owners.{센터 대표 id}). 앱과 이어지지 않은 회원(명부 user_id 가 빈)은 빠진다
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

    /*
     * 참여한 사람이 받은 메시지 가운데 읽지 않은 것을 지금 읽은 것으로 바꾼다 (회원, 트레이너 읽음). 내가 보낸 메시지의 읽은 시각은 그대로다.
     * 참여하지 않았으면 바꾸지 않고 그 문구를 돌려준다
     */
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

    // 메시지 푸시를 받는 계정: 보낸 사람이 아닌 쪽의 회원 계정, 트레이너. 대표는 넣지 않는다. 앱과 이어지지 않은 회원(명부 user_id 가 빈)은 빠진다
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

    // 회원 대화 목록에 나오는 대화: 그 명부 행(지금 센터)의 회원과 트레이너, 대표와 회원 대화 (12 회원 대화 목록, 회원 홈 메시지 아이콘의 점)
    public function scopeWhereListedForUser(Builder $query, CenterUser $centerUser): void
    {
        $query->where($query->qualifyColumn('center_user_id'), $centerUser->id)
            ->whereIn($query->qualifyColumn('type'), ConversationType::forUser());
    }

    // 트레이너 대화 목록에 나오는 대화: 그 센터에서 그 트레이너가 참여한 회원과 트레이너, 대표와 트레이너 대화 (12 트레이너 대화 목록, 03 트레이너 홈 문의 카드)
    public function scopeWhereListedForTrainer(Builder $query, Trainer $trainer, int $centerId): void
    {
        $query->where($query->qualifyColumn('center_id'), $centerId)
            ->where($query->qualifyColumn('trainer_id'), $trainer->id)
            ->whereIn($query->qualifyColumn('type'), ConversationType::forTrainer());
    }

    // 그 계정 기준 읽지 않은 수 (unread_count). 상대가 보낸 읽지 않은 메시지만 센다
    public function scopeWithUnreadCount(Builder $query, User|Trainer|Owner $account): void
    {
        $query->withCount(['messages as unread_count' => fn (Builder $messageQuery) => $messageQuery->unreadBy($account)]);
    }

    // 그 계정 기준 읽지 않은 메시지가 있는 대화 (03 트레이너 홈 문의 카드, 회원 홈 메시지 아이콘의 점). unread_count 와 같은 기준이다
    public function scopeWhereHasUnreadFor(Builder $query, User|Trainer|Owner $account): void
    {
        $query->whereHas('messages', fn (Builder $messageQuery) => $messageQuery->unreadBy($account));
    }

    // 그 회원이 이 대화 트레이너를 차단한 행 id (block_id). 차단하지 않았거나 트레이너가 없는 대화는 null 이다
    public function scopeWithBlockId(Builder $query, int $userId): void
    {
        $query->addSelect(['block_id' => Block::query()
            ->select('id')
            ->where('user_id', $userId)
            ->whereColumn('trainer_id', $query->qualifyColumn('trainer_id'))
            ->limit(1)]);
    }

    /*
     * 그 트레이너가 이 대화 회원 계정을 차단한 행 id (트레이너 API 의 block_id). 차단하지 않았거나 회원이 없는 대화는 null 이다.
     * 차단은 계정으로 두어 명부 행(지운 명부 행 포함)의 회원 계정으로 찾는다
     */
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

    // 명부에서 지운 회원도 이름이 보인다
    public function centerUser()
    {
        return $this->belongsTo(CenterUser::class)->withTrashed();
    }

    // 탈퇴한 트레이너도 이름이 보인다
    public function trainer()
    {
        return $this->belongsTo(Trainer::class)->withTrashed();
    }

    // 대화 센터의 대표. 탈퇴한 대표, 지운 센터의 대표도 이름이 보인다
    public function owner()
    {
        return $this->hasOneThrough(Owner::class, Center::class, 'id', 'id', 'center_id', 'owner_id')
            ->withTrashed()
            ->withTrashedParents();
    }

    // 회원, 트레이너가 이 대화를 신고한 행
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
