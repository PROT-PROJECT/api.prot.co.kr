<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\TrainerRequest;
use App\Http\Resources\TrainerDetailResource;
use App\Models\Availability;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\Trainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class TrainerController extends ApiController
{
    const NEXT_SLOT_COUNT = 3;

    public function index(TrainerRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $query = Trainer::query()
            ->whereNotSuspended()
            ->with('trainerProfile')
            ->withSatisfiedUserCount()
            ->when($request->filled('word'), function (Builder $query) use ($request) {
                $query->where('name', 'like', '%' . $request->word . '%');
            })
            ->when($request->filled('specialties'), function (Builder $query) use ($request) {
                $query->whereHas('trainerProfile', fn (Builder $profileQuery) => $profileQuery->where(function (Builder $specialtyQuery) use ($request) {
                    collect($request->specialties)->each(fn (string $specialty) => $specialtyQuery->orWhereJsonContains('specialties', $specialty));
                }));
            })
            ->when($request->filled('career_range'), function (Builder $query) use ($request) {
                $query->whereHas('trainerProfile', fn (Builder $profileQuery) => $profileQuery->whereCareerRange($request->career_range));
            });

        if ($request->boolean('is_mine')) {
            $query->whereLinkedTo($this->getCurrentCenterUserOrFail());
        } else {
            $query->whereActiveIn($center->id);
        }

        $trainers = $query->get();
        $isNextSlotOrder = $request->order_by === 'next_slot';
        [$startHour, $endHour] = [$request->filled('start_hour') ? (int) $request->start_hour : null, $request->filled('end_hour') ? (int) $request->end_hour : null];
        $perPage = (int) ($request->per_page ?? 10);
        $page = LengthAwarePaginator::resolveCurrentPage();

        if ($startHour !== null || $isNextSlotOrder) {
            $trainers->each(fn (Trainer $trainer) => $trainer->nextSlots = self::getNextSlots($trainer, $center, $startHour, $endHour));
            $trainers = $trainers->reject(fn (Trainer $trainer) => $startHour !== null && $trainer->nextSlots === []);
        }

        $pageTrainers = self::sortTrainers($trainers, $isNextSlotOrder)->forPage($page, $perPage)->values();
        $pageTrainers->each(fn (Trainer $trainer) => $trainer->nextSlots ??= self::getNextSlots($trainer, $center, $startHour, $endHour));

        $paginator = new LengthAwarePaginator($pageTrainers, $trainers->count(), $perPage, $page, [
            'path' => $request->url(),
            'query' => $request->query(),
        ]);

        return TrainerDetailResource::collection($paginator);
    }

    public function show(Trainer $trainer)
    {
        $center = $this->getTrainerViewingCenterOrFail($trainer);

        return $this->success(TrainerDetailResource::make($trainer->loadTrainerDetail($center->id)));
    }

    private static function getNextSlots(Trainer $trainer, Center $center, ?int $startHour, ?int $endHour): array
    {
        if (!CenterTrainer::isBookable($center->id, $trainer)) {
            return [];
        }

        $slots = [];

        for ($offset = 0; $offset < Availability::BOOKING_DAYS && count($slots) < self::NEXT_SLOT_COUNT; $offset++) {
            $date = today()->addDays($offset);

            foreach (Availability::getFreeSlots($trainer, $center, $date) as $time) {
                $isOutOfHours = $startHour !== null
                    && ($time < sprintf('%02d:00', $startHour) || $time >= sprintf('%02d:00', $endHour));

                if (!$isOutOfHours) {
                    $slots[] = $date->copy()->setTimeFromTimeString($time)->format('Y-m-d H:i:s');
                }
            }
        }

        return array_slice($slots, 0, self::NEXT_SLOT_COUNT);
    }

    private static function sortTrainers(Collection $trainers, bool $isNextSlotOrder): Collection
    {
        return $trainers->sort(function (Trainer $trainer, Trainer $other) use ($isNextSlotOrder) {
            if ($isNextSlotOrder) {
                $firstSlot = $trainer->nextSlots[0] ?? null;
                $otherFirstSlot = $other->nextSlots[0] ?? null;

                return [$firstSlot === null, $firstSlot, $trainer->id] <=> [$otherFirstSlot === null, $otherFirstSlot, $other->id];
            }

            return [(int) $other->satisfied_user_count, $trainer->id] <=> [(int) $trainer->satisfied_user_count, $other->id];
        });
    }
}
