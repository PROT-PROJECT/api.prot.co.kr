<?php

namespace App\Http\Controllers\Api;

use App\Enums\Weekday;
use App\Http\Requests\AvailabilityRequest;
use App\Models\Availability;
use App\Models\MembershipPause;
use App\Models\PtBooking;
use App\Models\PtProduct;
use App\Models\PtTicket;
use App\Models\Trainer;
use Carbon\Carbon;

// 회원 트레이너 시간표(시간표보기)와 예약 일정의 날짜 칸, 시간 칸. 회원의 지금 센터에 활동중으로 소속된 트레이너만 본다
class AvailabilityController extends ApiController
{
    /** 그 주 월 ~ 일의 예약 가능 칸(지금 센터 가능시간)과 마감 칸(그 트레이너의 바쁜 시간). 마감 칸에는 회원 이름을 내려주지 않는다
     */
    public function index(AvailabilityRequest $request, Trainer $trainer)
    {
        $centerUser = $this->getBookingCenterUserOrFail($trainer);

        $monday = Weekday::getMonday(Carbon::parse($request->date ?? 'today'));
        $nextMonday = $monday->copy()->addWeek();
        $availabilityQuery = Availability::query()
            ->where('trainer_id', $trainer->id)
            ->where('center_id', $centerUser->center_id);

        // 바쁜 시간은 센터와 상관없다 (다른 센터 수업과 신청도 마감이다). 그 주에 시작하는 것만 그 날짜 칸에 둔다
        $closed = Availability::getBusyRanges($trainer->id, $monday, $nextMonday)
            ->filter(fn (array $busy) => $busy['started_at'] >= $monday->format('Y-m-d H:i:s'))
            ->sortBy('started_at')
            ->map(fn (array $busy) => self::toCell($busy['started_at'], $busy['ended_at']))
            ->values()
            ->all();

        return $this->success([
            'started_on' => $monday->toDateString(),
            'ended_on' => $monday->copy()->addDays(6)->toDateString(),
            'availabilities' => Availability::getWeekCells($availabilityQuery, $monday),
            'closed' => $closed,
        ]);
    }

    /** 오늘부터 BOOKING_DAYS 일, 날짜마다 예약할 수 있는 시작 시각. 시작 시각이 없는 날은 프론트가 마감으로 그린다. 시간 새로고침도 이 API 를 다시 부른다.
     * 다회권(pt_ticket_id)이면 이용권 기간 밖의 날짜를 칸 없이 내려 준다 (신청이 그 날을 '이용권 기간 밖의 날짜입니다.' 로 거절한다, 정해야할것 연동-29)
     */
    public function slots(AvailabilityRequest $request, Trainer $trainer)
    {
        $centerUser = $this->getBookingCenterUserOrFail($trainer);

        // 고른 상품 또는 이용권의 1회 시간. 예약 옵션에서 고를 수 있는 것만 받는다
        $choice = $request->filled('pt_product_id')
            ? PtProduct::query()->bookableFor($centerUser->center_id, $trainer->id)->find($request->pt_product_id)
            : PtTicket::query()->usableFor($centerUser->id, $trainer->id)->find($request->pt_ticket_id);

        if (!$choice) {
            return $this->failed(PtBooking::NOT_BOOKABLE_PRODUCT_MESSAGE);
        }

        $ptTicket = $choice instanceof PtTicket ? $choice : null;

        $days = Availability::getBookingDays($trainer, $centerUser->center, $choice->lesson_minutes, null, $ptTicket,
            $centerUser->id, $ptTicket ? null : MembershipPause::getExpiryIfIssuedToday($centerUser->id, $choice->valid_days, (int) $choice->valid_months));

        // 이용권은 산 때의 규정, 새 결제는 지금 규정
        $rule = $centerUser->center->getCancelRule();
        [$cancelPolicy, $cancelHours] = $ptTicket?->getCancelPolicy($centerUser->center) ?? [$rule['booking_cancel_policy'], $rule['booking_cancel_hours']];

        return $this->success(Availability::withCancelDeadlines($days, $cancelPolicy, $cancelHours));
    }

    // 바쁜 시간 한 칸 { date, start_time, end_time }. 다음 날 0시에 끝나면 끝 시간은 24:00 이다
    private static function toCell(string $startedAt, string $endedAt): array
    {
        $startedAt = Carbon::parse($startedAt);
        $endedAt = Carbon::parse($endedAt);
        $isMidnightEnd = $endedAt->eq($startedAt->copy()->addDay()->startOfDay());

        return [
            'date' => $startedAt->toDateString(),
            'start_time' => $startedAt->format('H:i'),
            'end_time' => $isMidnightEnd ? '24:00' : $endedAt->format('H:i'),
        ];
    }
}
