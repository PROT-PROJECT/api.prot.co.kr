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
use App\Models\Payment;
use App\Models\PtBooking;
use App\Models\PtBookingOrder;
use App\Models\PtProduct;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Services\Notifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class PtBookingController extends ApiController
{
    public function index(PtBookingRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();
        $trainerId = auth()->id();

        $query = PtBooking::query()
            ->with([
                'center',
                'centerUser' => fn ($centerUserQuery) => $centerUserQuery
                    ->withUserStatusValues()
                    ->with(['trainerUsers' => fn ($trainerUserQuery) => $trainerUserQuery->where('trainer_id', $trainerId)->withHasCompletedLesson()]),
                'ptTicket' => fn ($ptTicketQuery) => $ptTicketQuery->withUsedCount(),
                'lesson',
            ])
            ->where('trainer_id', $trainerId)
            ->where('center_id', $center->id);

        if ($request->boolean('is_responded')) {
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

    public function show(PtBooking $ptBooking)
    {
        if ($ptBooking->trainer_id !== auth()->id()) {
            return $this->failed('내 예약 신청만 볼 수 있습니다.');
        }

        $currentCenter = auth()->user()->getCurrentCenter();

        return $this->success([
            ...PtBookingResource::make($ptBooking->load(['center', 'centerUser', 'lesson']))->resolve(),
            'is_current_center' => (int) ($currentCenter !== null && $currentCenter->id === $ptBooking->center_id),
            'is_start_passed' => (int) $ptBooking->hasScheduledStartPassed(),
        ]);
    }

    public function accept(PtBooking $ptBooking)
    {
        $result = DB::transaction(function () use ($ptBooking) {
            $trainer = Trainer::query()->lockForUpdate()->findOrFail(auth()->id());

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

            if ($ptBooking->hasScheduledStartPassed()) {
                return '지난 시간은 수락할 수 없습니다.';
            }

            $centerUser = CenterUser::withTrashed()->lockForUpdate()->findOrFail($ptBooking->center_user_id);

            if ($centerUser->trashed() || $centerUser->user?->trashed()) {
                return '탈퇴했거나 헬스장 회원 목록에서 삭제된 회원의 신청은 수락할 수 없습니다.';
            }

            $ptTicket = $ptBooking->pt_ticket_id === null ? null : PtTicket::withTrashed()->lockForUpdate()->findOrFail($ptBooking->pt_ticket_id);

            if (Lesson::hasOverlappingOf($trainer->id, $ptBooking->scheduled_started_at, $ptBooking->scheduled_ended_at)) {
                return Lesson::OVERLAPPING_MESSAGE;
            }

            if ($ptTicket) {
                $rejectedMessage = $ptTicket->getLessonRejectedMessage($ptBooking->scheduled_started_at);

                if ($rejectedMessage) {
                    return $rejectedMessage;
                }
            } else {
                $order = PtBookingOrder::query()->where('pt_booking_id', $ptBooking->id)->first();
                $ptProduct = $order ? $order->toPtProductSnapshot() : PtProduct::withTrashed()->findOrFail($ptBooking->pt_product_id);

                if ($ptProduct->type === PtProductType::TRIAL && $centerUser->hasTrialTicket()) {
                    return PtBooking::TRIAL_ONCE_MESSAGE;
                }

                $ptTicket = PtTicket::createForBooking($ptBooking, $ptProduct, now());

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

    private function isMyBooking(PtBooking $ptBooking, Center $center): bool
    {
        return $ptBooking->trainer_id === auth()->id() && $ptBooking->center_id === $center->id;
    }

}
