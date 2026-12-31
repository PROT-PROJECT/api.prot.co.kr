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

/*
 * 알림 종류. 받는 사람, 만드는 때, 문구는 설계서 15 알림.md "알림 종류" 표에 있다.
 * 종류를 더할 때는 아래 getRules 에 분류, 설정 항목, 목록 저장 여부를 같이 정한다
 */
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
    const PT_CANCEL_RULE_CHANGED = 'PT_CANCEL_RULE_CHANGED';
    const LESSON_CONFIRM_REQUESTED = 'LESSON_CONFIRM_REQUESTED';
    const LESSON_CONFIRM_DISPUTED = 'LESSON_CONFIRM_DISPUTED';
    const LESSON_NO_SHOW = 'LESSON_NO_SHOW';
    const LESSON_RESTORED = 'LESSON_RESTORED';
    const OWNER_LESSON_DISPUTED = 'OWNER_LESSON_DISPUTED';
    const OWNER_LESSON_RESTORED = 'OWNER_LESSON_RESTORED';
    // 대표 웹 알림 목록. 가리키는 행은 일이 난 센터(Center)이고 푸시는 보내지 않는다
    const OWNER_INQUIRY_RECEIVED = 'OWNER_INQUIRY_RECEIVED';
    const OWNER_CONSULTATION_REQUESTED = 'OWNER_CONSULTATION_REQUESTED';
    const OWNER_NOTICE_PUBLISHED = 'OWNER_NOTICE_PUBLISHED';
    const OWNER_COUPON_USED = 'OWNER_COUPON_USED';
    const OWNER_SUBSCRIPTION_PAID = 'OWNER_SUBSCRIPTION_PAID';
    const OWNER_HQ_NOTICE = 'OWNER_HQ_NOTICE';
    const PAUSE_DECIDED = 'PAUSE_DECIDED';
    const MEMBER_PAUSED = 'MEMBER_PAUSED';
    const PAUSE_RELEASED = 'PAUSE_RELEASED';
    const OWNER_PAUSE_REQUESTED = 'OWNER_PAUSE_REQUESTED';
    const LESSON_REGISTERED = 'LESSON_REGISTERED';
    // 트레이너의 기한 후 취소, 관리자의 수업 취소와 시각 변경, 환불로 취소된 수업. 가리키는 행은 수업이다
    const LESSON_CANCELED = 'LESSON_CANCELED';
    const LESSON_RESCHEDULED = 'LESSON_RESCHEDULED';
    // 트레이너의 정산표 이의와 대표가 그 보류를 푼 답 (새 서버가 보낸다). 가리키는 행은 센터(대표), 수업(트레이너)이다
    const OWNER_SETTLEMENT_OBJECTED = 'OWNER_SETTLEMENT_OBJECTED';
    const SETTLEMENT_ANSWERED = 'SETTLEMENT_ANSWERED';
    // 대표 승인이 필요한 요청(마감한 수업의 회차 복구, 예약 변경·취소)과 그 처리 결과 (새 서버가 보낸다)
    const OWNER_LESSON_REQUESTED = 'OWNER_LESSON_REQUESTED';
    const LESSON_REQUEST_ANSWERED = 'LESSON_REQUEST_ANSWERED';
    const REPORT_RESULT = 'REPORT_RESULT';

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
            self::PT_CANCEL_RULE_CHANGED => 'PT 취소 규정 변경',
            self::LESSON_CONFIRM_REQUESTED => '수업 확인 요청',
            self::LESSON_CONFIRM_DISPUTED => '수업 확인 보류',
            self::LESSON_NO_SHOW => '노쇼 처리',
            self::LESSON_RESTORED => '회차 복구',
            self::OWNER_LESSON_DISPUTED => '수업 확인',
            self::OWNER_LESSON_RESTORED => '회차 복구',
            self::OWNER_INQUIRY_RECEIVED => '회원 문의',
            self::OWNER_CONSULTATION_REQUESTED => '상담 신청',
            self::OWNER_NOTICE_PUBLISHED => '공지',
            self::OWNER_COUPON_USED => '쿠폰',
            self::OWNER_SUBSCRIPTION_PAID => '센터 이용 요금',
            self::OWNER_HQ_NOTICE => '본사 공지',
            self::PAUSE_DECIDED => '휴회 처리 결과',
            self::MEMBER_PAUSED => '회원 휴회',
            self::PAUSE_RELEASED => '휴회 해제',
            self::OWNER_PAUSE_REQUESTED => '휴회 신청',
            self::LESSON_REGISTERED => '수업 등록',
            self::LESSON_CANCELED => 'PT 수업 취소',
            self::LESSON_RESCHEDULED => 'PT 수업 변경',
            self::OWNER_SETTLEMENT_OBJECTED => '정산 문의',
            self::SETTLEMENT_ANSWERED => '정산 문의 답변',
            self::OWNER_LESSON_REQUESTED => '승인 요청',
            self::LESSON_REQUEST_ANSWERED => '요청 처리 결과',
            self::REPORT_RESULT => '신고 처리 결과',
        ];
        return $items[$value] ?? null;
    }

    // 분류 칩 (NotificationCategory). null 이면 칩이 없어 "전체" 에만 보인다
    public static function getCategory($type): ?string
    {
        return self::getRule($type)['category'];
    }

    // 끌 수 있는 설정 항목 (NotificationSettingType). null 이면 끌 수 없고 푸시 알림 허용만 따른다
    public static function getSettingType($type): ?string
    {
        return self::getRule($type)['setting_type'];
    }

    // 앱 안 알림 목록에 저장하는지. 메시지는 푸시로만 보낸다 (정해야할것 15-F5)
    public static function isListed($type): bool
    {
        return self::getRule($type)['is_listed'];
    }

    /*
     * 알림 카드와 푸시를 누르면 열 주소. $appPath 는 받는 사람 앱 경로 앞부분(회원 '', 트레이너 '/trainer', AuthUtils::getAppPath)이다.
     * $notifiable 은 알림이 가리키는 행이다. 그 행의 회원, 트레이너로 가는 알림(readsNotifiable)만 넘기고, 다른 알림이거나 그 행이 지워졌으면 null 이다.
     * 메시지와 수업 종료, 수업일지 도착은 그 대화(회원 수신 화면 860:21314, 1:6532), 공지와 이벤트 게시는 그 게시글(13), 수업 만족도 응답은 트레이너 회원 만족도 화면이다.
     * PT 예약 승인, 반려는 회원 예약 상세(/pt/requests/{id}), PT 예약 신청, 변경, 취소는 트레이너 수업 예약 승인 화면(/trainer/schedule/requests/{id})이다 (Figma 수정본 12-04)
     * 루틴 시작 알림은 회원 루틴 확인(/routine)이다
     * 아래는 사용자 지시 12-11 로 정했다 (정해야할것 확정된 것 연동-30)
     *   수업 30분 전: 회원은 마이피티(/pt), 트레이너는 그 수업 회원의 회원 상세(/trainer/users/{명부 행 id}). 두 앱 알림 화면의 다가오는 일정 줄과 같은 곳이다
     *   수업일지 미작성은 트레이너 지난 수업 기록, 회원 체크인과 담당 회원 등록은 그 회원의 회원 상세, 문의 답변은 회원 문의내역, 가능시간 변경은 그 트레이너 시간표(/trainers/{id}/schedule)다
     * 상담 수락, 반려(상담 결과를 보여 주는 회원 화면이 없다), 후기 등록, 헬스장 이용 안내, 대표가 센터에서 삭제한 회원의 회원 상세로 가는 알림, 탈퇴한 트레이너의 가능시간 변경 알림, 가리키는 행이 없어진 알림과
     * 예전에 수업일지(lesson_journal)를 가리키던 수업일지 도착 알림은 null 이고, 푸시는 알림 화면을 열고 알림 카드는 누를 곳이 없다
     */
    public static function getUrl(string $type, string $appPath, ?string $notifiableType, ?int $notifiableId, ?Model $notifiable): ?string
    {
        if (self::getOwnerUrl($type) !== null) {
            return self::getOwnerUrl($type);
        }

        $isTrainerApp = self::isTrainerApp($appPath);

        return match (true) {
            $type === self::MESSAGE_RECEIVED || $notifiableType === (new Conversation())->getMorphClass() => "{$appPath}/messages/{$notifiableId}",
            in_array($type, [self::NOTICE_PUBLISHED, self::EVENT_PUBLISHED], true) => "{$appPath}/news/{$notifiableId}",
            $type === self::SATISFACTION_RECEIVED => "{$appPath}/mypage/satisfaction",
            $type === self::REVIEW_CREATED => "{$appPath}/mypage/reviews",
            $type === self::ROUTINE_REMINDER => "{$appPath}/routine",
            $type === self::LESSON_CONFIRM_REQUESTED => "{$appPath}/home",
            $type === self::LESSON_CONFIRM_DISPUTED => "{$appPath}/mypage/confirmations",
            in_array($type, [self::LESSON_NO_SHOW, self::LESSON_RESTORED, self::LESSON_REGISTERED], true) => "{$appPath}/pt",
            in_array($type, [self::LESSON_CANCELED, self::LESSON_RESCHEDULED], true) => $isTrainerApp ? "{$appPath}/schedule" : "{$appPath}/pt",
            $type === self::LESSON_REQUEST_ANSWERED => $isTrainerApp ? "{$appPath}/mypage/confirmations" : "{$appPath}/pt",
            $type === self::SETTLEMENT_ANSWERED => "{$appPath}/mypage/settlement/sheet",
            in_array($type, [self::PT_BOOKING_ACCEPTED, self::PT_BOOKING_REJECTED], true) => "{$appPath}/pt/requests/{$notifiableId}",
            in_array($type, [self::PT_BOOKING_REQUESTED, self::PT_BOOKING_RESCHEDULED, self::PT_BOOKING_CANCELED], true) => "{$appPath}/schedule/requests/{$notifiableId}",
            $type === self::LESSON_REMINDER && !$isTrainerApp => "{$appPath}/pt",
            $type === self::JOURNAL_MISSING => "{$appPath}/lessons/records",
            in_array($type, [self::CONSULTATION_ACCEPTED, self::CONSULTATION_REJECTED], true) && $notifiableId !== null => "{$appPath}/pt/consult/{$notifiableId}",
            $type === self::PAUSE_DECIDED => "{$appPath}/mypage/pause",
            $type === self::REPORT_RESULT => "{$appPath}/mypage/reports",
            $type === self::INQUIRY_ANSWERED => "{$appPath}/mypage/inquiry/history",
            $type === self::POINT_EXPIRING => "{$appPath}/mypage/points?center_id={$notifiableId}",
            $type === self::COUPON_EXPIRING => "{$appPath}/mypage/coupons?center_id={$notifiableId}",
            $notifiable === null => null,
            // 탈퇴한 트레이너(soft delete)는 시간표 API 가 없는 트레이너(404)라 볼 시간표가 없어 주소를 두지 않는다
            // 탈퇴 전에 보낸 푸시는 주소가 남아있고, 회원앱 시간표 화면이 404 를 받으면 탈퇴한 트레이너라고 안내한다
            $type === self::AVAILABILITY_CHANGED => $notifiable->trainer->trashed() ? null : "{$appPath}/trainers/{$notifiable->trainer_id}/schedule",
            // 트레이너가 받는 수업 30분 전, 회원 체크인, 담당 회원 등록. 가리키는 수업, 출석, 담당 행의 명부 행(CenterUser)이 회원 상세 주소다
            // 대표가 센터에서 삭제한 회원(명부 행 soft delete)은 회원 상세 API 가 없는 명부 행(404)이라 볼 회원 상세가 없어 주소를 두지 않는다
            // 삭제 전에 보낸 푸시는 주소가 남아있고, 트레이너앱 회원 상세가 404 를 받으면 센터에서 삭제된 회원이라고 안내한다
            in_array($type, [self::LESSON_REMINDER, self::CHECK_IN, self::USER_ASSIGNED], true) => $notifiable->centerUser->trashed() ? null : "{$appPath}/users/{$notifiable->center_user_id}",
            default => null,
        };
    }

    /*
     * 알림 카드와 푸시가 여는 화면($url, getUrl)이 트레이너의 지금 센터만 여는 화면일 때 그 센터 (사용자 지시 12-11, 정해야할것 확정된 것 트레이너연동-28).
     * 여러 센터에서 일하는 트레이너가 지금 센터가 아닌 센터의 알림을 누르면 앱이 이 센터를 지금 센터로 고른 뒤 연다 (알림 화면 다가오는 일정 줄과 같다, 트레이너연동-7)
     *   수업 30분 전과 수업일지 미작성은 그 수업, 회원 체크인은 그 출석, 공지와 이벤트 게시는 그 게시글, PT 예약 신청, 변경, 취소는 그 신청의 센터이고,
     *   담당 회원 등록은 담당 행에 센터 칸이 없어 그 회원 명부 행의 센터다
     *   수업 예약 승인 화면은 다른 센터 신청도 열지만 지금 센터 신청만 승인할 수 있어서 같이 고른다
     * 회원앱 알림(헬스장을 바꾸지 않는다), 지금 센터와 상관없이 열리는 화면(대화, 회원 만족도), 갈 곳이 없는 알림($url null), 가리키는 행이 없어진 알림은 null 이다
     * 받는 트레이너($account)가 퇴사했거나 지운 센터도 null 이다. 지금 센터로 고를 수 없어(센터 고르기가 거절한다) 고르지 않고 그 화면을 연다
     *   수업 예약 승인은 다른 센터 신청도 읽기 전용으로 보여 주고, 다른 화면은 그 화면이 안내한다 (회원 상세의 '담당 회원이 아닙니다.' 등)
     */
    public static function getCenterId(string $type, string $appPath, ?string $url, ?Model $notifiable, Model $account, ?int $notifiableId = null): ?int
    {
        // 대표 알림은 가리키는 행이 센터라 그 id 를 센터로 고른다
        if (self::getOwnerUrl($type) !== null) {
            // 본사 공지는 센터가 없다
            return $notifiableId !== null && $account->canUseCenterId($notifiableId) ? $notifiableId : null;
        }

        if (!self::opensTrainerCenterScreen($type, $appPath) || $url === null || $notifiable === null) {
            return null;
        }

        $centerId = $type === self::USER_ASSIGNED ? $notifiable->centerUser->center_id : $notifiable->center_id;

        return $account->canUseCenterId($centerId) ? $centerId : null;
    }

    // 주소(getUrl)나 센터(getCenterId)를 만들 때 가리키는 행의 값을 읽는 알림. 알림 목록과 푸시는 이 알림만 그 행을 받는다
    // $appPath 는 받는 사람 앱 경로 앞부분이다. 트레이너앱은 지금 센터만 여는 화면으로 가는 알림도 그 행의 센터를 읽는다
    public static function readsNotifiable(string $type, string $appPath): bool
    {
        $readsForUrl = in_array($type, [self::LESSON_REMINDER, self::CHECK_IN, self::USER_ASSIGNED, self::AVAILABILITY_CHANGED], true);

        return $readsForUrl || self::opensTrainerCenterScreen($type, $appPath);
    }

    // 대표 알림을 누르면 여는 화면. 대표 알림이 아니면 null. 상수로 두면 getValues 가 값으로 읽어 함수로 둔다
    private static function getOwnerUrl(string $type): ?string
    {
        // 배열은 `A, B => 주소` 에서 B 에만 주소가 붙어 match 로 쓴다
        return match ($type) {
            self::OWNER_INQUIRY_RECEIVED, self::OWNER_LESSON_DISPUTED, self::OWNER_LESSON_RESTORED => '/owner/dashboard',
            self::OWNER_CONSULTATION_REQUESTED => '/owner/consultations',
            self::OWNER_NOTICE_PUBLISHED, self::OWNER_HQ_NOTICE => '/owner/notices',
            self::OWNER_COUPON_USED => '/owner/points',
            self::OWNER_PAUSE_REQUESTED => '/owner/pauses',
            self::OWNER_SUBSCRIPTION_PAID => '/owner/settings/billing',
            self::OWNER_SETTLEMENT_OBJECTED => '/owner/settlements',
            self::OWNER_LESSON_REQUESTED => '/owner/dashboard',
            default => null,
        };
    }

    // 받는 사람 앱이 트레이너앱인지 ($appPath 는 getUrl 과 같다)
    private static function isTrainerApp(string $appPath): bool
    {
        return $appPath === AuthUtils::getAppPath(Trainer::class);
    }

    // 트레이너앱에서 지금 센터만 여는 화면(회원 상세, 지난 수업 기록, 게시글, 수업 예약 승인)으로 가는 알림인지 (getCenterId)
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
            self::LESSON_CONFIRM_DISPUTED,
            self::LESSON_CANCELED,
            self::LESSON_RESCHEDULED,
            self::LESSON_REQUEST_ANSWERED,
            self::SETTLEMENT_ANSWERED,
        ], true);
    }

    // readsNotifiable 알림이 가리키는 행과 같이 받을 관계 (행 모델별). getUrl 이 삭제한 회원, 탈퇴한 트레이너인지 보고, getCenterId 가 담당 회원 등록의 센터를 읽는다
    // 공지(Notice)와 PT 예약(PtBooking)은 자기 센터 칸만 읽어 받을 관계가 없다
    public static function getNotifiableRelations(): array
    {
        return [
            Lesson::class => ['centerUser'],
            CheckIn::class => ['centerUser'],
            TrainerUser::class => ['centerUser'],
            Availability::class => ['trainer'],
        ];
    }

    // 그 분류에 드는 종류 (목록, 개수 조회)
    public static function typesOf(string $category): array
    {
        return collect(self::getValues())
            ->filter(fn (string $type) => self::getCategory($type) === $category)
            ->values()
            ->all();
    }

    // 광고성 정보인지. 푸시를 마케팅 수신에 동의한 사람에게만, 밤이 아닐 때만 보낸다 (SendNotification). 알림 목록은 설정 항목(getSettingType)만 따른다
    public static function isMarketing($type): bool
    {
        return $type === self::EVENT_PUBLISHED;
    }

    private static function getRule($type): array
    {
        return self::getRules()[$type] ?? throw new InvalidArgumentException("알 수 없는 알림 종류입니다: {$type}");
    }

    // 종류마다 [분류, 설정 항목, 목록 저장]. 상수로 두면 getValues 가 표까지 값으로 읽어 함수로 둔다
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
            // 회원이 예약 시간을 바꿀 때 트레이너에게 간다 (07 예약 변경). 신청, 취소와 같은 트레이너 PT 예약 알림 설정을 따른다
            self::PT_BOOKING_RESCHEDULED => $rule(NotificationCategory::PT, NotificationSettingType::PT_BOOKING),
            self::PT_BOOKING_ACCEPTED => $rule(NotificationCategory::PT, NotificationSettingType::PT_REQUEST_RESULT),
            self::LESSON_REGISTERED => $rule(NotificationCategory::PT, NotificationSettingType::PT_REQUEST_RESULT),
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
            // 회원이 수업 만족도에 좋아요로 응답할 때 수업 트레이너에게 간다 (Figma 트레이너앱 push 1:10839)
            self::SATISFACTION_RECEIVED => $rule(null, null),
            self::INQUIRY_ANSWERED => $rule(null, null),
            // 트레이너가 회원 일지에 켠 시작 알림 (09). 분류 칩이 없어 전체에만 보이고, 회원 알림설정의 출석 알림을 따른다 (정해야할것 트레이너-21)
            self::ROUTINE_REMINDER => $rule(null, NotificationSettingType::ATTENDANCE),
            // 센터가 PROT 이용을 해지하거나 이용이 끝날 때, 해지를 취소할 때 그 센터 회원과 트레이너에게 간다 (17, 고객 답 12-14). 정보 삭제 예정을 알리는 안내라 끌 수 없다
            self::CENTER_USAGE => $rule(null, null),
            self::POINT_EXPIRING => $rule(null, null),
            self::COUPON_EXPIRING => $rule(null, null),
            self::PT_CANCEL_RULE_CHANGED => $rule(null, null),
            self::LESSON_CONFIRM_REQUESTED => $rule(null, null),
            self::LESSON_CONFIRM_DISPUTED => $rule(null, null),
            self::LESSON_NO_SHOW => $rule(null, null),
            self::LESSON_RESTORED => $rule(null, null),
            self::OWNER_LESSON_DISPUTED => $rule(null, null),
            self::OWNER_LESSON_RESTORED => $rule(null, null),
            self::OWNER_INQUIRY_RECEIVED => $rule(null, null),
            self::OWNER_CONSULTATION_REQUESTED => $rule(null, null),
            self::OWNER_NOTICE_PUBLISHED => $rule(null, null),
            self::OWNER_COUPON_USED => $rule(null, null),
            self::OWNER_SUBSCRIPTION_PAID => $rule(null, null),
            self::OWNER_HQ_NOTICE => $rule(null, null),
            self::PAUSE_DECIDED => $rule(null, null),
            self::MEMBER_PAUSED => $rule(null, null),
            self::PAUSE_RELEASED => $rule(null, null),
            self::OWNER_PAUSE_REQUESTED => $rule(null, null),
            self::LESSON_CANCELED => $rule(NotificationCategory::PT, null),
            self::LESSON_RESCHEDULED => $rule(NotificationCategory::PT, null),
            self::OWNER_SETTLEMENT_OBJECTED => $rule(null, null),
            self::SETTLEMENT_ANSWERED => $rule(null, null),
            self::OWNER_LESSON_REQUESTED => $rule(null, null),
            self::LESSON_REQUEST_ANSWERED => $rule(NotificationCategory::PT, null),
            self::REPORT_RESULT => $rule(null, null),
        ];
    }
}
