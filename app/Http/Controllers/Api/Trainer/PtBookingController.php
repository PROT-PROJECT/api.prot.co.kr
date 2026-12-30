<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\LessonStatus;
use App\Enums\NotificationType;
use App\Enums\PtBookingStatus;
use App\Enums\PtProductType;
use App\Exceptions\TossPaymentException;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\PtBookingRequest;
use App\Http\Resources\PtBookingResource;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Lesson;
use App\Models\MembershipPause;
use App\Models\Payment;
use App\Models\PtBooking;
use App\Models\PtBookingOrder;
use App\Models\PtProduct;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Services\Notifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/*
 * 트레이너 PT 예약 신청 목록(응답 대기, 응답 완료)과 요청 상세의 수락, 반려. 지금 센터의 신청만 다룬다 (다른 센터 신청은 홈에서 센터를 바꾼 뒤 본다).
 * 수락하면 수업이 생기고, 상품을 고른 신청이면 그 상품으로 PT 이용권도 만든다. 결제(Payment)는 만들지 않는다 (정해야할것 00-5, 00-14, 07-9)
 */
class PtBookingController extends ApiController
{
    /** 응답 대기(is_responded 0): 예약 시각이 지나지 않은 대기 신청, 최근에 신청한 것부터. 응답 완료(1): 승인, 반려, 승인 뒤 회원이 취소한 신청, 최근에 응답한 것부터.
     * 예약 시각이 지난 대기 신청은 응답 대기에서 빠진다 (정해야할것 07-6). 03 트레이너 홈 승인 대기 수도 이 목록의 total 이다
     */
    public function index(PtBookingRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();
        $trainerId = auth()->id();

        $query = PtBooking::query()
            ->with([
                'center',
                // 요청 상세 "이용중" 은 로그인한 트레이너 기준 상태다. 회원마다 상태 쿼리를 보내지 않게 같이 읽는다
                'centerUser' => fn ($centerUserQuery) => $centerUserQuery
                    ->withUserStatusValues()
                    ->with(['trainerUsers' => fn ($trainerUserQuery) => $trainerUserQuery->where('trainer_id', $trainerId)->withHasCompletedLesson()]),
                // 요청 상세 "11번째" (round). 승인한 신청은 생긴 수업의 회차다
                'ptTicket' => fn ($ptTicketQuery) => $ptTicketQuery->withUsedCount(),
                'lesson',
            ])
            ->where('trainer_id', $trainerId)
            ->where('center_id', $center->id);

        if ($request->boolean('is_responded')) {
            // 승인한 뒤 회원이 취소한 신청(CANCELED, 수락 시각이 있다)도 응답한 신청으로 남겨 결과 '취소' 로 보인다 (07 승인 뒤 취소)
            $query->where(fn (Builder $respondedQuery) => $respondedQuery
                ->whereIn('status', [PtBookingStatus::ACCEPTED, PtBookingStatus::REJECTED])
                ->orWhere(fn (Builder $canceledQuery) => $canceledQuery->where('status', PtBookingStatus::CANCELED)->whereNotNull('responded_at')))
                ->orderByDesc('responded_at')
                ->orderByDesc('id');
        } else {
            $query->whereAwaiting()
                ->latest()
                ->latest('id');
        }

        return PtBookingResource::collection($query->paginate($request->per_page ?? 10));
    }

    /** 신청 한 건 (수업 예약 승인 화면, Figma 수정본 997:19968). PT 예약 신청, 변경, 취소 알림을 누르면 열린다.
     * 내 신청이면 센터와 상관없이 보여 준다. 수락, 반려는 지금 센터의 시작 전 신청만 해서 is_current_center, is_start_passed 로 버튼을 둘지 정한다
     */
    public function show(PtBooking $ptBooking)
    {
        if ($ptBooking->trainer_id !== auth()->id()) {
            return $this->failed('내 예약 신청만 볼 수 있습니다.');
        }

        $currentCenter = auth()->user()->getCurrentCenter();

        return $this->success([
            ...PtBookingResource::make($ptBooking->load(['center', 'centerUser', 'lesson']))->resolve(),
            'is_current_center' => (int) ($currentCenter !== null && $currentCenter->id === $ptBooking->center_id),
            // 예약 시각 정각부터 지난 신청이다. 수락은 그보다 30분 앞서 막힌다 (PtBooking::isApprovalDeadlinePassed)
            'is_start_passed' => (int) $ptBooking->hasScheduledStartPassed(),
        ]);
    }

    /** 수락. 수업(SCHEDULED)이 생기고, 상품을 고른 신청이면 그 상품으로 이용권을 만든다. 회원에게 알림이 간다
     */
    public function accept(PtBooking $ptBooking)
    {
        $result = DB::transaction(function () use ($ptBooking) {
            /*
             * 신청과 같은 순서(트레이너, 신청, 명부 행, 이용권)로 잡아 교착이 없다. 트레이너 행은 같은 시간 수업 겹침을, 신청 행은 같은 신청의 두 번 수락과 회원 취소를 막는다.
             * 대표 환불(Payment::refund)도 이용권 행을 잡고 예정 수업을 취소하므로, 이용권 행을 잡은 뒤에 환불 여부를 본다
             */
            $trainer = Trainer::query()->lockForUpdate()->findOrFail(auth()->id());

            // 지금 센터는 트레이너 행을 잡은 뒤에 본다. 잠금을 기다리는 사이 그 센터에서 퇴사 처리됐거나 지금 센터가 바뀌었으면 수락하지 않는다 (휴직은 수락한다, 정해야할것 07-14)
            $center = $trainer->getCurrentCenter();

            if (!$center) {
                return Center::NOT_SELECTED_MESSAGE;
            }

            if (!$this->isMyBooking($ptBooking, $center)) {
                return PtBooking::NOT_MY_BOOKING_MESSAGE;
            }

            $ptBooking = PtBooking::query()->lockForUpdate()->findOrFail($ptBooking->id);

            if ($ptBooking->status !== PtBookingStatus::PENDING) {
                return PtBooking::ALREADY_RESPONDED_MESSAGE;
            }

            if (PtBooking::isApprovalDeadlinePassed($ptBooking->scheduled_started_at)) {
                return PtBooking::APPROVAL_DEADLINE_PASSED_MESSAGE;
            }

            $centerUser = CenterUser::withTrashed()->lockForUpdate()->findOrFail($ptBooking->center_user_id);

            // 탈퇴했거나 대표가 명부에서 지운 회원에게는 이용권과 수업을 만들지 않는다. 그 신청은 반려로 처리한다
            if ($centerUser->trashed() || $centerUser->user?->trashed()) {
                return '탈퇴했거나 헬스장 회원 목록에서 삭제된 회원의 신청은 수락할 수 없습니다.';
            }

            $ptTicket = $ptBooking->pt_ticket_id === null ? null : PtTicket::withTrashed()->lockForUpdate()->findOrFail($ptBooking->pt_ticket_id);

            if (Lesson::hasOverlappingOf($trainer->id, $ptBooking->scheduled_started_at, $ptBooking->scheduled_ended_at)) {
                return Lesson::OVERLAPPING_MESSAGE;
            }

            // 신청 뒤에 대표가 환불했거나 지운 이용권, 남은 횟수가 없는 이용권, 신청 뒤 대표가 고친 이용권 기간 밖의 날짜 (회원 예약 변경은 이 가운데 환불, 삭제와 기간만 본다)
            if ($ptTicket) {
                $rejectedMessage = $ptTicket->getLessonRejectedMessage($ptBooking->scheduled_started_at);

                if ($rejectedMessage) {
                    return $rejectedMessage;
                }
            } else {
                if (MembershipPause::isPausedOn($centerUser->id, substr($ptBooking->scheduled_started_at, 0, 10))) {
                    return MembershipPause::PAUSED_MESSAGE;
                }

                // 신청 뒤 상품을 숨기거나 지워도 신청 때 고른 상품으로 이용권을 만든다 (10 다른 묶음 모델에 더할 것 5)
                // 신청 때 토스페이먼츠로 결제한 신청은 결제 주문 때의 상품 값(이름, 횟수, 1회 시간, 가격, 유효 개월)으로 만든다. 결제한 뒤 상품을 고쳐도 결제한 값의 이용권이 생긴다 (사용자 지시 11-30)
                $order = PtBookingOrder::query()->where('pt_booking_id', $ptBooking->id)->first();
                $ptProduct = $order ? $order->toPtProductSnapshot() : PtProduct::withTrashed()->findOrFail($ptBooking->pt_product_id);

                if ($ptProduct->type === PtProductType::TRIAL && $centerUser->hasTrialTicket()) {
                    return PtBooking::TRIAL_ONCE_MESSAGE;
                }

                // 상품은 수락한 날이 1일 차다. 그 기간 밖의 수업은 이용권을 만들기 전에 거절한다
                if (substr($ptBooking->scheduled_started_at, 0, 10) > MembershipPause::getExpiryIfIssuedToday($centerUser->id, $ptProduct->valid_days, (int) $ptProduct->valid_months)) {
                    return '이용 기간이 지난 뒤의 수업이라 수락할 수 없습니다.';
                }

                $ptTicket = PtTicket::createForBooking($ptBooking, $ptProduct, now());

                // 신청 때 토스페이먼츠로 결제한 신청이면 그 결제에 새 이용권을 잇는다. 결제가 없는 무료 체험은 잇지 않는다 (사용자 지시 11-30, 정해야할것 07-9)
                Payment::linkPtTicket($ptBooking, $ptTicket);
            }

            Lesson::query()->create([
                'center_id' => $ptBooking->center_id,
                'center_user_id' => $ptBooking->center_user_id,
                'trainer_id' => $ptBooking->trainer_id,
                'pt_ticket_id' => $ptTicket->id,
                'pt_booking_id' => $ptBooking->id,
                'round' => $ptTicket->getUsedCount() + 1,
                'scheduled_started_at' => $ptBooking->scheduled_started_at,
                'scheduled_ended_at' => $ptBooking->scheduled_ended_at,
                'status' => LessonStatus::SCHEDULED,
            ]);

            $ptBooking->update([
                'status' => PtBookingStatus::ACCEPTED,
                'responded_at' => now()->format('Y-m-d H:i:s'),
                'pt_ticket_id' => $ptTicket->id,
            ]);

            Notifier::send([$centerUser->user], NotificationType::PT_BOOKING_ACCEPTED, "{$trainer->name} 트레이너", 'PT 예약이 승인됐어요', $ptBooking);

            return $ptBooking;
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(PtBookingResource::make($result));
    }

    /** 반려. 예약 시각이 지난 대기 신청도 반려한다. 회원에게 알림이 간다
     */
    public function reject(PtBooking $ptBooking)
    {
        $center = $this->getCurrentCenterOrFail();

        if (!$this->isMyBooking($ptBooking, $center)) {
            return $this->failed(PtBooking::NOT_MY_BOOKING_MESSAGE);
        }

        try {
            $result = DB::transaction(fn () => $ptBooking->reject());
        } catch (TossPaymentException $exception) {
            return $this->failed($exception->getMessage());
        }

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(PtBookingResource::make($result));
    }

    // 로그인한 트레이너가 지금 센터에서 받은 신청
    private function isMyBooking(PtBooking $ptBooking, Center $center): bool
    {
        return $ptBooking->trainer_id === auth()->id() && $ptBooking->center_id === $center->id;
    }

}
