<?php

namespace App\Http\Controllers\Api;

use App\Enums\ConsentDocument;
use App\Http\Requests\CenterUserRequest;
use App\Http\Resources\CenterUserResource;
use App\Http\Resources\UserResource;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

class CenterUserController extends ApiController
{
    const NOT_FOUND_CENTER_MESSAGE = '헬스장을 찾을 수 없습니다.';

    const THIRD_PARTY_AGREEMENT_REQUIRED_MESSAGE = '헬스장에 개인정보를 제공하는 데 동의해주세요.';

    const NAME_MISMATCH_MESSAGE = '헬스장에 등록된 이름과 달라 연결할 수 없어요. 헬스장에 확인해 주세요.';

    /** 회원 센터 고르기 (가입의 센터 선택, 헬스장 변경). 명부 행을 잇거나 만들고 지금 센터로 정한다.
     * 처음 연결하는 센터는 그 센터에 개인정보를 제공하는 데 동의해야 하고, 동의한 시각은 명부 행의 linked_at 이다
     */
    public function store(CenterUserRequest $request)
    {
        $center = Center::query()->find($request->center_id);

        if (!$center) {
            return $this->failed(self::NOT_FOUND_CENTER_MESSAGE);
        }

        // 센터 목록에는 없지만 목록을 연 뒤 이용이 끝났을 수 있다
        if (!$center->isUsable()) {
            return $this->failed(Center::UNUSABLE_MESSAGE);
        }

        $alreadyLinked = false;
        $centerUser = DB::transaction(function () use ($request, $center, &$alreadyLinked) {
            // 같은 회원의 두 요청이 줄을 서게 계정 행을 잡는다. 뒤 요청은 앞 요청이 이은 행을 찾는다
            $user = User::query()->lockForUpdate()->findOrFail(auth()->id());

            $centerUser = CenterUser::query()
                ->where('center_id', $center->id)
                ->where('user_id', $user->id)
                ->first();

            $alreadyLinked = $centerUser !== null;

            if (!$centerUser) {
                if (!$center->canRegisterMembers()) {
                    throw new HttpResponseException($this->failed(Center::MEMBER_PROCESSING_AGREEMENT_MESSAGE));
                }

                if (!$request->boolean('agrees.third_party')) {
                    throw new HttpResponseException($this->failed(self::THIRD_PARTY_AGREEMENT_REQUIRED_MESSAGE));
                }

                $centerUser = $this->linkOrCreate($center, $user);
                $user->recordConsent(ConsentDocument::CENTER_THIRD_PARTY, $center->id);
            }

            $user->update(['center_id' => $center->id]);

            return $centerUser;
        });

        return $this->success([
            'already_linked' => $alreadyLinked,
            'center_user' => CenterUserResource::make($centerUser),
            // 화면이 보낸 예전 센터 대신 고른 센터를 돌려줘 앱이 저장된 내 정보를 고른 센터로 바꾼다
            'user' => UserResource::make(auth()->user()->ignoreRequestedCenter()->refresh()->load('center')),
        ]);
    }

    /*
     * 이 계정과 이어진 행이 없을 때. 같은 번호의 이어지지 않은 행(대표가 추가한 회원)에 잇고, 없으면 새 행을 만든다.
     * 대표 회원 추가(11)와 같이 센터 행을 잡은 뒤 만들어, 같은 센터에 같은 번호의 행이 둘 생기지 않게 한다.
     * 잠그는 순서는 명부 행, 센터다 (00 공통 규칙). 고칠 수 있는 같은 번호 행(이어지지 않은 행, 탈퇴한 계정과 이어진 예전 행)을 id 로 먼저 잡고 센터 행을 잡는다.
     * 센터 잠금 앞에서는 범위로 잠그지 않는다 (빈 범위를 잠그면 새 행을 넣는 두 요청이 서로의 범위 잠금을 기다린다).
     * 센터 행을 잡은 뒤 같은 번호 행을 잠그는 조회로 다시 읽는다. 센터 잠금을 기다리는 사이 대표가 같은 번호로 추가한 회원에 잇는다 (단위 13 점검. 앞의 조회는 그 전 스냅샷이다).
     * 같은 번호 행을 만드는 요청은 모두 센터 행을 잡은 뒤에 범위로 읽어 범위 잠금끼리 기다리지 않는다.
     * 그 사이 관리자가 센터를 지웠으면 만들지 않는다 (관리자 센터 삭제는 센터 행을 잡고 명부 행이 없는지 본다).
     * 대표가 지운 행은 되살리지 않는다 (지운 행은 기본 조회에서 빠진다)
     */
    private function linkOrCreate(Center $center, User $user): CenterUser
    {
        CenterUser::lockSameContact($center->id, $user->contact);

        $lockedCenter = Center::query()->whereKey($center->id)->lockForUpdate()->first();

        if (!$lockedCenter) {
            throw new HttpResponseException($this->failed(self::NOT_FOUND_CENTER_MESSAGE));
        }

        // 잠금을 기다리는 사이 합의 표시가 취소됐으면 연결하지 않는다
        if (!$lockedCenter->canRegisterMembers()) {
            throw new HttpResponseException($this->failed(Center::MEMBER_PROCESSING_AGREEMENT_MESSAGE));
        }

        $sameContactRows = CenterUser::findSameContactLocked($center->id, $user->contact);
        // 지점 제공 동의를 철회해 연결이 끊긴 행(withdrawn_user_id)은 원래 계정만 이어받는다. 다른 계정은 새 행을 받는다
        $unlinkedCenterUser = $sameContactRows->first(fn (CenterUser $centerUser) => $centerUser->user_id === null
            && ($centerUser->withdrawn_user_id === null || (int) $centerUser->withdrawn_user_id === $user->id));

        if ($unlinkedCenterUser) {
            if ($unlinkedCenterUser->isNameMismatch($user->name)) {
                throw new HttpResponseException($this->failed(self::NAME_MISMATCH_MESSAGE));
            }

            $unlinkedCenterUser->update(['user_id' => $user->id, 'withdrawn_user_id' => null, 'linked_at' => now()->toDateTimeString()]);

            return $unlinkedCenterUser;
        }

        $sameContactRows->filter(fn (CenterUser $centerUser) => $centerUser->user_id === null && $centerUser->withdrawn_user_id !== null)
            ->each(fn (CenterUser $withdrawnCenterUser) => $withdrawnCenterUser->delete());

        // 탈퇴 7일 뒤 같은 번호로 새로 가입한 회원은 예전 계정의 기록을 잇지 않는다. 예전 계정과 이어진 행은 지우고 새 행을 만든다 (정해야할것 01-F)
        CenterUser::query()
            ->whereKey($sameContactRows->modelKeys())
            ->whereHas('user', fn (Builder $userQuery) => $userQuery->onlyTrashed())
            ->get()
            ->each(fn (CenterUser $oldCenterUser) => $oldCenterUser->delete());

        return CenterUser::query()->create([
            'center_id' => $center->id,
            'user_id' => $user->id,
            'name' => $user->name,
            'contact' => $user->contact,
            'email' => null,
            'joined_on' => today()->toDateString(),
            'linked_at' => now()->toDateTimeString(),
        ]);
    }
}
