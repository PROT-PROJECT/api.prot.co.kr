<?php

namespace App\Enums;

use App\Models\Availability;
use App\Models\CheckIn;
use App\Models\Conversation;
use App\Models\Lesson;
use App\Models\Trainer;
use App\Models\TrainerUser;
use App\Utils\AuthUtils;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final class NotificationType extends Enum
{
    const LESSON_REMINDER = 'LESSON_REMINDER';
    const LESSON_ENDED = 'LESSON_ENDED';
    const JOURNAL_WRITTEN = 'JOURNAL_WRITTEN';
    const JOURNAL_MISSING = 'JOURNAL_MISSING';
    const PT_BOOKING_REQUESTED = 'PT_BOOKING_REQUESTED';
    const PT_BOOKING_CANCELED = 'PT_BOOKING_CANCELED';
    const PT_BOOKING_RESCHEDULED = 'PT_BOOKING_RESCHEDULED';
    const PT_BOOKING_ACCEPTED = 'PT_BOOKING_ACCEPTED';
    const PT_BOOKING_REJECTED = 'PT_BOOKING_REJECTED';
    const AVAILABILITY_CHANGED = 'AVAILABILITY_CHANGED';
    const CONSULTATION_ACCEPTED = 'CONSULTATION_ACCEPTED';
    const CONSULTATION_REJECTED = 'CONSULTATION_REJECTED';
    const USER_ASSIGNED = 'USER_ASSIGNED';
    const NOTICE_PUBLISHED = 'NOTICE_PUBLISHED';
    const EVENT_PUBLISHED = 'EVENT_PUBLISHED';
    const CHECK_IN = 'CHECK_IN';
    const MESSAGE_RECEIVED = 'MESSAGE_RECEIVED';
    const REVIEW_CREATED = 'REVIEW_CREATED';
    const SATISFACTION_RECEIVED = 'SATISFACTION_RECEIVED';
    const INQUIRY_ANSWERED = 'INQUIRY_ANSWERED';
    const ROUTINE_REMINDER = 'ROUTINE_REMINDER';
    const CENTER_USAGE = 'CENTER_USAGE';
    const POINT_EXPIRING = 'POINT_EXPIRING';
    const COUPON_EXPIRING = 'COUPON_EXPIRING';

    public static function getLabel($value)
    {
        $items = [
            self::LESSON_REMINDER => '수업 30분 전',
            self::LESSON_ENDED => 'PT 수업 종료',
            self::JOURNAL_WRITTEN => '수업일지 도착',
            self::JOURNAL_MISSING => '수업일지 미작성',
            self::PT_BOOKING_REQUESTED => 'PT 예약 신청',
            self::PT_BOOKING_CANCELED => 'PT 예약 취소',
            self::PT_BOOKING_RESCHEDULED => 'PT 예약 변경',
            self::PT_BOOKING_ACCEPTED => 'PT 예약 승인',
            self::PT_BOOKING_REJECTED => 'PT 예약 반려',
            self::AVAILABILITY_CHANGED => '가능시간 변경',
            self::CONSULTATION_ACCEPTED => '상담 수락',
            self::CONSULTATION_REJECTED => '상담 반려',
            self::USER_ASSIGNED => '담당 회원 등록',
            self::NOTICE_PUBLISHED => '공지 등록',
            self::EVENT_PUBLISHED => '이벤트 등록',
            self::CHECK_IN => '회원 체크인',
            self::MESSAGE_RECEIVED => '메시지',
            self::REVIEW_CREATED => '후기 등록',
            self::SATISFACTION_RECEIVED => '수업 만족도 응답',
            self::INQUIRY_ANSWERED => '문의 답변',
            self::ROUTINE_REMINDER => '루틴 시작 알림',
            self::CENTER_USAGE => '헬스장 이용 안내',
            self::POINT_EXPIRING => '포인트 소멸 예정',
            self::COUPON_EXPIRING => '쿠폰 만료 예정',
        ];
        return $items[$value] ?? null;
    }

    public static function getCategory($type): ?string
    {
        return self::getRule($type)['category'];
    }

    public static function getSettingType($type): ?string
    {
        return self::getRule($type)['setting_type'];
    }

    public static function isListed($type): bool
    {
        return self::getRule($type)['is_listed'];
    }

    public static function getUrl(string $type, string $appPath, ?string $notifiableType, ?int $notifiableId, ?Model $notifiable): ?string
    {
        $isTrainerApp = self::isTrainerApp($appPath);

        return match (true) {
            $type === self::MESSAGE_RECEIVED || $notifiableType === (new Conversation())->getMorphClass() => "{$appPath}/messages/{$notifiableId}",
            in_array($type, [self::NOTICE_PUBLISHED, self::EVENT_PUBLISHED], true) => "{$appPath}/news/{$notifiableId}",
            $type === self::SATISFACTION_RECEIVED => "{$appPath}/mypage/satisfaction",
            $type === self::REVIEW_CREATED => "{$appPath}/mypage/reviews",
            $type === self::ROUTINE_REMINDER => "{$appPath}/routine",
            in_array($type, [self::PT_BOOKING_ACCEPTED, self::PT_BOOKING_REJECTED], true) => "{$appPath}/pt/requests/{$notifiableId}",
            in_array($type, [self::PT_BOOKING_REQUESTED, self::PT_BOOKING_RESCHEDULED, self::PT_BOOKING_CANCELED], true) => "{$appPath}/schedule/requests/{$notifiableId}",
            $type === self::LESSON_REMINDER && !$isTrainerApp => "{$appPath}/pt",
            $type === self::JOURNAL_MISSING => "{$appPath}/lessons/records",
            $type === self::INQUIRY_ANSWERED => "{$appPath}/mypage/inquiry/history",
            $type === self::POINT_EXPIRING => "{$appPath}/mypage/points?center_id={$notifiableId}",
            $type === self::COUPON_EXPIRING => "{$appPath}/mypage/coupons?center_id={$notifiableId}",
            $notifiable === null => null,
            $type === self::AVAILABILITY_CHANGED => $notifiable->trainer->trashed() ? null : "{$appPath}/trainers/{$notifiable->trainer_id}/schedule",
            in_array($type, [self::LESSON_REMINDER, self::CHECK_IN, self::USER_ASSIGNED], true) => $notifiable->centerUser->trashed() ? null : "{$appPath}/users/{$notifiable->center_user_id}",
            default => null,
        };
    }

    public static function getCenterId(string $type, string $appPath, ?string $url, ?Model $notifiable, Model $account): ?int
    {
        if (!self::opensTrainerCenterScreen($type, $appPath) || $url === null || $notifiable === null) {
            return null;
        }

        $centerId = $type === self::USER_ASSIGNED ? $notifiable->centerUser->center_id : $notifiable->center_id;

        return $account->canUseCenterId($centerId) ? $centerId : null;
    }

    public static function readsNotifiable(string $type, string $appPath): bool
    {
        $readsForUrl = in_array($type, [self::LESSON_REMINDER, self::CHECK_IN, self::USER_ASSIGNED, self::AVAILABILITY_CHANGED], true);

        return $readsForUrl || self::opensTrainerCenterScreen($type, $appPath);
    }

    private static function isTrainerApp(string $appPath): bool
    {
        return $appPath === AuthUtils::getAppPath(Trainer::class);
    }

    private static function opensTrainerCenterScreen(string $type, string $appPath): bool
    {
        return self::isTrainerApp($appPath) && in_array($type, [
            self::LESSON_REMINDER,
            self::JOURNAL_MISSING,
            self::CHECK_IN,
            self::USER_ASSIGNED,
            self::NOTICE_PUBLISHED,
            self::EVENT_PUBLISHED,
            self::PT_BOOKING_REQUESTED,
            self::PT_BOOKING_RESCHEDULED,
            self::PT_BOOKING_CANCELED,
        ], true);
    }

    public static function getNotifiableRelations(): array
    {
        return [
            Lesson::class => ['centerUser'],
            CheckIn::class => ['centerUser'],
            TrainerUser::class => ['centerUser'],
            Availability::class => ['trainer'],
        ];
    }

    public static function typesOf(string $category): array
    {
        return collect(self::getValues())
            ->filter(fn (string $type) => self::getCategory($type) === $category)
            ->values()
            ->all();
    }

    public static function isMarketing($type): bool
    {
        return $type === self::EVENT_PUBLISHED;
    }

    private static function getRule($type): array
    {
        return self::getRules()[$type] ?? throw new InvalidArgumentException("알 수 없는 알림 종류입니다: {$type}");
    }

    private static function getRules(): array
    {
        $rule = fn (?string $category, ?string $settingType, bool $isListed = true) => [
            'category' => $category,
            'setting_type' => $settingType,
            'is_listed' => $isListed,
        ];

        return [
            self::LESSON_REMINDER => $rule(NotificationCategory::PT, null),
            self::LESSON_ENDED => $rule(NotificationCategory::PT, null),
            self::JOURNAL_WRITTEN => $rule(NotificationCategory::PT, null),
            self::JOURNAL_MISSING => $rule(NotificationCategory::PT, null),
            self::PT_BOOKING_REQUESTED => $rule(NotificationCategory::PT, NotificationSettingType::PT_BOOKING),
            self::PT_BOOKING_CANCELED => $rule(NotificationCategory::PT, NotificationSettingType::PT_BOOKING),
            self::PT_BOOKING_RESCHEDULED => $rule(NotificationCategory::PT, NotificationSettingType::PT_BOOKING),
            self::PT_BOOKING_ACCEPTED => $rule(NotificationCategory::PT, NotificationSettingType::PT_REQUEST_RESULT),
            self::PT_BOOKING_REJECTED => $rule(NotificationCategory::PT, NotificationSettingType::PT_REQUEST_RESULT),
            self::AVAILABILITY_CHANGED => $rule(NotificationCategory::PT, null),
            self::CONSULTATION_ACCEPTED => $rule(NotificationCategory::PT, NotificationSettingType::PT_REQUEST_RESULT),
            self::CONSULTATION_REJECTED => $rule(NotificationCategory::PT, NotificationSettingType::PT_REQUEST_RESULT),
            self::USER_ASSIGNED => $rule(NotificationCategory::PT, null),
            self::NOTICE_PUBLISHED => $rule(NotificationCategory::NOTICE, NotificationSettingType::NEWS),
            self::EVENT_PUBLISHED => $rule(NotificationCategory::EVENT, NotificationSettingType::NEWS),
            self::CHECK_IN => $rule(null, NotificationSettingType::ATTENDANCE),
            self::MESSAGE_RECEIVED => $rule(null, NotificationSettingType::MESSAGE, false),
            self::REVIEW_CREATED => $rule(null, null),
            self::SATISFACTION_RECEIVED => $rule(null, null),
            self::INQUIRY_ANSWERED => $rule(null, null),
            self::ROUTINE_REMINDER => $rule(null, NotificationSettingType::ATTENDANCE),
            self::CENTER_USAGE => $rule(null, null),
            self::POINT_EXPIRING => $rule(null, null),
            self::COUPON_EXPIRING => $rule(null, null),
        ];
    }
}
