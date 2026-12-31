<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\TrainerUserResource;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\CenterTrainer;
use App\Models\Conversation;
use App\Models\Lesson;
use App\Models\LessonJournal;
use App\Models\PtBooking;
use App\Models\Trainer;
use App\Models\TrainerProfile;
use App\Models\TrainerUser;
use App\Services\LinkPreview;
use App\Utils\StringUtils;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ApiController extends Controller
{
    public function failed($message = "not allowed")
    {
        return response()->json([
            "message" => $message,
            'status_code' => 403
        ], 403);
    }

    public function success($data = null, $message = "성공적으로 처리되었습니다.")
    {
        return response()->json([
            "success" => true,
            "data" => $data,
            "message" => $message
        ], 200);
    }

    protected function getCurrentCenterOrFail(): Center
    {
        $center = auth()->user()->getCurrentCenter();

        if (!$center) {
            throw new HttpResponseException($this->failed(Center::NOT_SELECTED_MESSAGE));
        }

        return $center;
    }

    protected function getCurrentCenterUserOrFail(): CenterUser
    {
        $center = $this->getCurrentCenterOrFail();
        $centerUser = $this->findCenterUserOf($center);

        if (!$centerUser) {
            throw new HttpResponseException($this->failed(Center::NOT_SELECTED_MESSAGE));
        }

        return $centerUser->setRelation('center', $center);
    }

    protected function findCurrentCenterUser(): ?CenterUser
    {
        $center = auth()->user()->getCurrentCenter();

        return $center ? $this->findCenterUserOf($center) : null;
    }

    private function findCenterUserOf(Center $center): ?CenterUser
    {
        return CenterUser::query()
            ->where('center_id', $center->id)
            ->where('user_id', auth()->id())
            ->first();
    }

    protected function getBookingCenterUserOrFail(?Trainer $trainer): CenterUser
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        if (!$trainer || !CenterTrainer::isBookable($centerUser->center_id, $trainer)) {
            throw new HttpResponseException($this->failed(PtBooking::NOT_BOOKABLE_TRAINER_MESSAGE));
        }

        return $centerUser;
    }

    protected function getTrainerViewingCenterOrFail(Trainer $trainer): Center
    {
        $center = $this->getCurrentCenterOrFail();

        if (!$this->isTrainerViewableIn($center, $trainer)) {
            throw new HttpResponseException($this->failed(TrainerProfile::NOT_CENTER_TRAINER_MESSAGE));
        }

        return $center;
    }

    protected function canViewTrainer(Trainer $trainer): bool
    {
        $center = auth()->user()->getCurrentCenter();

        // 그 센터 명부에 있는 동안만이다 (트레이너 목록, 프로필과 같다)
        return $center !== null && $this->findCenterUserOf($center) !== null && $this->isTrainerViewableIn($center, $trainer);
    }

    private function isTrainerViewableIn(Center $center, Trainer $trainer): bool
    {
        $centerUser = $this->findCenterUserOf($center);

        return Trainer::query()
            ->whereKey($trainer->id)
            ->whereNotSuspended()
            ->where(fn (Builder $visibleQuery) => $visibleQuery
                ->whereActiveIn($center->id)
                ->when($centerUser, fn (Builder $linkedQuery) => $linkedQuery->orWhere(fn (Builder $orQuery) => $orQuery->whereLinkedTo($centerUser))))
            ->exists();
    }

    protected function getManagedCenterUserOrFail(int $centerUserId): CenterUser
    {
        $center = $this->getCurrentCenterOrFail();

        $centerUser = CenterUser::query()
            ->where('center_id', $center->id)
            ->whereHas('trainerUsers', fn (Builder $trainerUserQuery) => $trainerUserQuery->where('trainer_id', auth()->id()))
            ->find($centerUserId);

        if (!$centerUser) {
            throw new HttpResponseException($this->failed(CenterUser::NOT_MANAGED_MESSAGE));
        }

        return $centerUser->setRelation('center', $center);
    }

    protected function getTrainerUserList(Request $request, int $trainerId, int $centerId): AnonymousResourceCollection
    {
        $managedQuery = fn () => TrainerUser::query()->whereManagedBy($trainerId, $centerId);

        $trainerUsers = $managedQuery()
            ->withUserStatusValues()
            ->withActivityValues()
            ->when($request->filled('word'), fn (Builder $wordQuery) => $wordQuery
                ->whereHas('centerUser', fn (Builder $centerUserQuery) => $centerUserQuery->where('name', 'like', '%' . $request->word . '%')))
            ->when($request->filled('status'), fn (Builder $statusQuery) => $statusQuery->whereUserStatus($request->status))
            // sort=schedule 은 일정순(트레이너앱), name 은 이름순, 그 외는 최근 활동순(대표 웹)
            ->when($request->sort === 'name', fn (Builder $sortQuery) => $sortQuery->orderByName())
            ->when($request->sort === 'schedule', fn (Builder $sortQuery) => $sortQuery->orderByNextLesson())
            ->when(!in_array($request->sort, ['name', 'schedule'], true), fn (Builder $sortQuery) => $sortQuery
                ->orderByDesc('last_activity_at')
                ->orderByDesc('trainer_users.id'))
            ->paginate($request->per_page ?? 10);

        return TrainerUserResource::collection($trainerUsers)->additional([
            'total_count' => $managedQuery()->count(),
            'status_counts' => collect(UserStatus::getTrainerValues())
                ->mapWithKeys(fn (string $status) => [$status => $managedQuery()->whereUserStatus($status)->count()]),
        ]);
    }

    protected function checkTrainerLessonOrFail(Lesson $lesson): void
    {
        $center = $this->getCurrentCenterOrFail();

        if ($lesson->trainer_id !== auth()->id() || $lesson->center_id !== $center->id) {
            throw new HttpResponseException($this->failed(Lesson::NOT_MY_LESSON_MESSAGE));
        }
    }

    protected function respondJournalLinkPreview(Lesson $lesson, LinkPreview $linkPreview): JsonResponse
    {
        $journal = $lesson->journal;

        if ($journal?->written_at === null) {
            return $this->failed(LessonJournal::NOT_WRITTEN_MESSAGE);
        }

        if ($journal->link_url === null) {
            return $this->failed(LessonJournal::NO_LINK_MESSAGE);
        }

        return $this->success($linkPreview->getPreview($journal->link_url));
    }

    protected function whereMaskedNameOrContact(Builder $query, string $word): Builder
    {
        $contactWord = StringUtils::removeHyphen($word);

        return $query->where('name', $word)
            ->when(filled($contactWord), fn (Builder $contactQuery) => $contactQuery->orWhere('contact', $contactWord));
    }

    protected function filterAccounts(Builder $query, Request $request, array $wordColumns, bool $isMasked = false): Builder
    {
        $query
            ->when($request->filled('center_id'), function (Builder $centerQuery) use ($request) {
                $centerQuery->where('center_id', $request->center_id);
            })
            ->when($request->filled('word'), function (Builder $wordQuery) use ($request, $wordColumns, $isMasked) {
                $wordQuery->where(function (Builder $columnQuery) use ($request, $wordColumns, $isMasked) {
                    if ($isMasked) {
                        $this->whereMaskedNameOrContact($columnQuery, $request->word);
                    } else {
                        $contactWord = StringUtils::removeHyphen($request->word);

                        $columnQuery->where('name', 'like', '%' . $request->word . '%')
                            ->when(filled($contactWord), fn (Builder $contactQuery) => $contactQuery->orWhere('contact', 'like', '%' . $contactWord . '%'));
                    }

                    foreach ($wordColumns as $column) {
                        $columnQuery->orWhere($column, 'like', '%' . $request->word . '%');
                    }
                });
            })
            ->when($request->filled('started_at'), function (Builder $startedQuery) use ($request) {
                $startedQuery->where('created_at', '>=', $request->started_at);
            })
            ->when($request->filled('ended_at'), function (Builder $endedQuery) use ($request) {
                $endedQuery->where('created_at', '<=', $request->ended_at . ' 23:59:59');
            });

        return $this->sortByRequest($query, $request);
    }

    protected function sortByRequest(Builder $query, Request $request, ?callable $defaultSort = null, array $columns = []): Builder
    {
        if (!$request->filled('order_by')) {
            return $defaultSort ? $defaultSort($query) : $query->latest()->latest('id');
        }

        $direction = $request->order_direction === 'asc' ? 'asc' : 'desc';
        $column = $columns[$request->order_by] ?? $request->order_by;

        return $query->orderBy($column, $direction)
            ->when($column !== 'id', fn (Builder $idQuery) => $idQuery->orderBy($idQuery->qualifyColumn('id'), $direction));
    }

    protected function checkParticipantOrFail(Conversation $conversation): void
    {
        if (!$conversation->isParticipant(auth()->user())) {
            throw new HttpResponseException($this->failed(Conversation::NOT_PARTICIPANT_MESSAGE));
        }
    }
}
