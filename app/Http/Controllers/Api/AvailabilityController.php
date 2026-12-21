<?php

namespace App\Http\Controllers\Api;

use App\Enums\Weekday;
use App\Http\Requests\AvailabilityRequest;
use App\Models\Availability;
use App\Models\PtBooking;
use App\Models\PtProduct;
use App\Models\PtTicket;
use App\Models\Trainer;
use Carbon\Carbon;

class AvailabilityController extends ApiController
{
    public function index(AvailabilityRequest $request, Trainer $trainer)
    {
        $centerUser = $this->getBookingCenterUserOrFail($trainer);

        $monday = Weekday::getMonday(Carbon::parse($request->date ?? 'today'));
        $nextMonday = $monday->copy()->addWeek();
        $availabilityQuery = Availability::query()
            ->where('trainer_id', $trainer->id)
            ->where('center_id', $centerUser->center_id);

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

    public function slots(AvailabilityRequest $request, Trainer $trainer)
    {
        $centerUser = $this->getBookingCenterUserOrFail($trainer);

        $choice = $request->filled('pt_product_id')
            ? PtProduct::query()->bookableFor($centerUser->center_id, $trainer->id)->find($request->pt_product_id)
            : PtTicket::query()->usableFor($centerUser->id, $trainer->id)->find($request->pt_ticket_id);

        if (!$choice) {
            return $this->failed(PtBooking::NOT_BOOKABLE_PRODUCT_MESSAGE);
        }

        $ptTicket = $choice instanceof PtTicket ? $choice : null;

        $days = Availability::getBookingDays($trainer, $centerUser->center, $choice->lesson_minutes, null, $ptTicket);

        return $this->success(Availability::withCancelDeadlines($days, $centerUser->center->booking_cancel_policy, $centerUser->center->booking_cancel_hours));
    }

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
