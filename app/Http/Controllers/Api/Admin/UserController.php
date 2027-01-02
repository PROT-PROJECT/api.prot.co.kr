<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\UserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Database\Eloquent\Builder;

// 회원 계정 관리 (트레이너 계정은 TrainerController, 대표 계정은 OwnerController). 계정은 가입으로만 생겨 등록이 없다
class UserController extends ApiController
{
    public function index(UserRequest $request)
    {
        /*
         * 상태(status)는 활동 중, 정지, 탈퇴다. 보내지 않으면 탈퇴하지 않은 계정이 모두 온다. 탈퇴 사유는 탈퇴한 계정에만 있어 사유로 거르면 탈퇴한 계정만 본다 (16).
         * 계정 복구는 사유를 비우므로 복구한 계정은 사유로 걸리지 않는다
         */
        $query = User::query()
            ->with('center')
            ->when($request->filled('status'), fn (Builder $statusQuery) => $statusQuery->whereAdminStatus($request->status))
            ->when($request->filled('withdraw_reason'), fn (Builder $reasonQuery) => $reasonQuery->onlyTrashed()->where('withdraw_reason', $request->withdraw_reason));

        $this->filterAccounts($query, $request, ['nickname'], true);

        return UserResource::collection($query->paginate($request->per_page ?? 10));
    }

    // 탈퇴한 계정도 연다 (라우트 withTrashed). 탈퇴 시각과 사유가 같이 간다 (16)
    public function show(User $user)
    {
        return $this->success(UserResource::make($user->load(['center', 'consentRecords' => fn ($query) => $query->with('center')->latest('agreed_at')->latest('id')])));
    }

    // 관리자가 고친 닉네임은 회원이 바꾼 시각(nickname_changed_at)으로 남기지 않는다
    public function update(UserRequest $request, User $user)
    {
        $nickname = $request->validated('nickname');

        if ($nickname !== null && $nickname !== $user->nickname && ($rejection = $user->getNicknameRejection($nickname))) {
            return $this->failed($rejection);
        }

        try {
            $user->update($request->validated());
        } catch (UniqueConstraintViolationException) {
            return $this->failed(User::NICKNAME_TAKEN_MESSAGE);
        }

        return $this->success(UserResource::make($user->load('center')));
    }

    // 이용 정지와 정지 해제 (User::changeSuspension). 탈퇴한 계정도 정지해서 재가입을 막을 수 있다 (라우트 withTrashed)
    public function updateSuspension(UserRequest $request, User $user)
    {
        $rejectedMessage = $user->changeSuspension($request->boolean('is_suspended'));

        return $rejectedMessage ? $this->failed($rejectedMessage) : $this->success();
    }

    // 탈퇴 처리. 회원 탈퇴와 같은 withdraw 를 불러 7일 안이면 회원 로그인에서 withdrawn 으로 나온다
    public function destroy(UserRequest $request)
    {
        User::query()
            ->whereIn('id', $request->ids)
            ->get()
            ->each(fn (User $user) => $user->withdraw(null));

        return $this->success();
    }
}
