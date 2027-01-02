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
    // 에러 반환 시 해당 함수만 사용, 프론트에서 403시 자동으로 메세지 팝업처리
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

    /*
     * 로그인한 사람의 지금 센터 (회원, 트레이너, 대표 API 가 같이 쓴다. 00 공통 규칙 지금 센터).
     * 비어 있거나 지워졌으면 failed('선택한 헬스장이 없습니다.') 응답으로 요청을 끝낸다
     */
    protected function getCurrentCenterOrFail(): Center
    {
        $center = auth()->user()->getCurrentCenter();

        if (!$center) {
            throw new HttpResponseException($this->failed(Center::NOT_SELECTED_MESSAGE));
        }

        return $center;
    }

    /*
     * 로그인한 회원의 지금 센터 명부 행 (회원 API 가 같이 쓴다. 00 공통 규칙 센터 회원 데이터).
     * 지금 센터가 없거나 그 센터에 이어진 명부 행이 없으면 failed('선택한 헬스장이 없습니다.') 응답으로 요청을 끝낸다.
     * center 관계에는 지금 센터를 넣어 둔다
     */
    protected function getCurrentCenterUserOrFail(): CenterUser
    {
        $center = $this->getCurrentCenterOrFail();
        $centerUser = $this->findCenterUserOf($center);

        if (!$centerUser) {
            throw new HttpResponseException($this->failed(Center::NOT_SELECTED_MESSAGE));
        }

        return $centerUser->setRelation('center', $center);
    }

    /*
     * 로그인한 회원의 지금 센터 명부 행. 지금 센터가 없거나 그 센터에 이어진 명부 행이 없으면 null 이다.
     * 실패 알림 대신 0 을 내려 주는 홈의 숫자(회원 홈 메시지 아이콘의 점)가 쓴다. 지금 센터로 일하는 다른 회원 API 는 getCurrentCenterUserOrFail 로 막는다
     */
    protected function findCurrentCenterUser(): ?CenterUser
    {
        $center = auth()->user()->getCurrentCenter();

        return $center ? $this->findCenterUserOf($center) : null;
    }

    // 로그인한 회원의 그 센터 명부 행. 없으면 null
    private function findCenterUserOf(Center $center): ?CenterUser
    {
        return CenterUser::query()
            ->where('center_id', $center->id)
            ->where('user_id', auth()->id())
            ->first();
    }

    /*
     * 회원이 지금 센터에서 그 트레이너를 예약할 때의 명부 행 (07 트레이너 시간표, 예약 일정 시간 칸, 예약 옵션, 예약 신청).
     * 지금 센터 명부 행이 없으면 failed('선택한 헬스장이 없습니다.'), 그 센터에 활동중으로 소속된 트레이너 계정이 아니면
     * failed('이 헬스장에서 예약할 수 없는 트레이너입니다.') 응답으로 요청을 끝낸다
     */
    protected function getBookingCenterUserOrFail(?Trainer $trainer): CenterUser
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        if (!$trainer || !CenterTrainer::isBookable($centerUser->center_id, $trainer)) {
            throw new HttpResponseException($this->failed(PtBooking::NOT_BOOKABLE_TRAINER_MESSAGE));
        }

        return $centerUser;
    }

    /*
     * 회원이 그 트레이너의 프로필과 리뷰를 볼 때의 지금 센터 (06 트레이너 프로필, 리뷰 전체보기).
     * 지금 센터에 활동중(ACTIVE)으로 소속된 트레이너, 또는 내 지금 센터 명부 행과 이어지고(TrainerUser) 그 센터 소속이 퇴사가 아닌 트레이너만 본다 (정해야할것 06-3).
     * 지금 센터가 없으면 failed('선택한 헬스장이 없습니다.'), 볼 수 없는 트레이너면 failed('이 헬스장의 트레이너가 아닙니다.') 응답으로 요청을 끝낸다
     */
    protected function getTrainerViewingCenterOrFail(Trainer $trainer): Center
    {
        $center = $this->getCurrentCenterOrFail();

        if (!$this->isTrainerViewableIn($center, $trainer)) {
            throw new HttpResponseException($this->failed(TrainerProfile::NOT_CENTER_TRAINER_MESSAGE));
        }

        return $center;
    }

    /*
     * 회원이 지금 센터에서 그 트레이너의 프로필을 볼 수 있는지 (getTrainerViewingCenterOrFail 과 같은 기준). 지금 센터가 없으면 볼 수 없다.
     * 수업 만족도 응답 완료 모달이 [트레이너 프로필 보기]를 둘지 정한다 (퇴사한 트레이너, 헬스장을 바꾼 뒤의 예전 센터 트레이너는 볼 수 없다)
     */
    protected function canViewTrainer(Trainer $trainer): bool
    {
        $center = auth()->user()->getCurrentCenter();

        // 그 센터 명부에 있는 동안만이다 (트레이너 목록, 프로필과 같다)
        return $center !== null && $this->findCenterUserOf($center) !== null && $this->isTrainerViewableIn($center, $trainer);
    }

    // 그 센터에서 회원이 그 트레이너를 볼 수 있는지. 명부 행이 없어도 활동중 트레이너는 본다 (트레이너 목록과 같은 기준이라 명부 행이 없다고 막지 않는다). 이용이 정지된 트레이너는 볼 수 없다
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

    /*
     * 로그인한 트레이너의 담당 회원 명부 행 (트레이너가 회원 루틴, 수업, 회원 상세, 코칭 메모를 다룰 때 같이 쓴다. 00 공통 규칙 담당 회원 확인).
     * 지금 센터의 명부 행이고 TrainerUser 로 이어져 있어야 한다. 지금 센터가 없으면 failed('선택한 헬스장이 없습니다.'),
     * 담당 회원이 아니면 failed('담당 회원이 아닙니다.') 응답으로 요청을 끝낸다. center 관계에는 지금 센터를 넣어 둔다
     */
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

    /*
     * 트레이너의 그 센터 담당 회원 목록 (11 트레이너앱 회원 목록, 대표 웹 트레이너의 회원 리스트 패널). 지운 명부 행은 빠진다.
     * 이름 검색(word)과 트레이너 기준 상태(status)로 거르고 최근활동순으로 준다: 마지막 활동이 있는 행 먼저, 늦은 것부터, 같으면 연결 id 역순 (정해야할것 11-F).
     * DESC 정렬은 MySQL, SQLite 모두 null 을 뒤에 둔다. 칩 인원(status_counts)과 총 인원(total_count)은 검색어, 상태와 상관없이 센다
     */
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

    /*
     * 로그인한 트레이너의 지금 센터 수업인지 확인한다 (08 트레이너 수업 상세, 메모, 종료, 세트 완료, 수업일지, 임시저장).
     * 지금 센터가 없으면 failed('선택한 헬스장이 없습니다.'), 내 수업이 아니거나 지금 센터 수업이 아니면(센터를 바꾼 뒤 예전 센터 수업 주소로 들어온 경우)
     * failed('본인 수업이 아닙니다.') 응답으로 요청을 끝낸다
     */
    protected function checkTrainerLessonOrFail(Lesson $lesson): void
    {
        $center = $this->getCurrentCenterOrFail();

        if ($lesson->trainer_id !== auth()->id() || $lesson->center_id !== $center->id) {
            throw new HttpResponseException($this->failed(Lesson::NOT_MY_LESSON_MESSAGE));
        }
    }

    /*
     * 첨부 자료 카드: 회원에게 보낸 수업일지에 붙인 외부 링크의 미리보기 (회원앱 수업일지확인 LessonLinkPreviewController, 대표 웹 수업일지 Owner\LessonController).
     * 아무 주소나 서버에 읽히지 않게 주소 대신 수업을 받아 그 일지에 붙은 링크만 읽는다. 그 수업을 볼 수 있는지는 부르는 쪽이 먼저 확인한다
     */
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

    /*
     * 관리자 목록의 헤더 클릭 정렬(order_by, order_direction). order_by 는 부르는 쪽 FormRequest 의 in: 규칙으로 받을 칸만 온다.
     * 같은 값(같은 날짜, 신고 0건, 일괄 탈퇴로 같은 초의 deleted_at 등)끼리는 MySQL 이 순서를 정하지 않아 페이지를 넘길 때 행이 겹치거나 빠지므로 id 를 같은 방향으로 더한다.
     * $columns: 화면이 보내는 이름과 정렬할 칸이 다를 때 (리뷰 신고 수 report_count 는 withCount 의 reports_count)
     * $defaultSort: order_by 가 없을 때의 정렬. 없으면 최근 등록순이다
     */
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

    /*
     * 로그인한 사람이 참여한 대화인지 확인한다 (12 회원, 트레이너의 대화 상세, 세 역할의 메시지 목록. 읽음과 보내기는 Conversation::readBy, sendMessageFrom 이 확인한다).
     * 참여하지 않았으면 failed('참여하지 않은 대화입니다.') 응답으로 요청을 끝낸다 (Conversation::isParticipant)
     */
    protected function checkParticipantOrFail(Conversation $conversation): void
    {
        if (!$conversation->isParticipant(auth()->user())) {
            throw new HttpResponseException($this->failed(Conversation::NOT_PARTICIPANT_MESSAGE));
        }
    }
}
