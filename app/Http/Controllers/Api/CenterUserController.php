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

    public function store(CenterUserRequest $request)
    {
        $center = Center::query()->find($request->center_id);

        if (!$center) {
            return $this->failed(self::NOT_FOUND_CENTER_MESSAGE);
        }

        if (!$center->isUsable()) {
            return $this->failed(Center::UNUSABLE_MESSAGE);
        }

        $centerUser = DB::transaction(function () use ($request, $center) {
            $user = User::query()->lockForUpdate()->findOrFail(auth()->id());

            $centerUser = CenterUser::query()
                ->where('center_id', $center->id)
                ->where('user_id', $user->id)
                ->first();

            if (!$centerUser) {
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
            'center_user' => CenterUserResource::make($centerUser),
            'user' => UserResource::make(auth()->user()->ignoreRequestedCenter()->refresh()->load('center')),
        ]);
    }

    private function linkOrCreate(Center $center, User $user): CenterUser
    {
        CenterUser::lockSameContact($center->id, $user->contact);

        if (!Center::query()->whereKey($center->id)->lockForUpdate()->first()) {
            throw new HttpResponseException($this->failed(self::NOT_FOUND_CENTER_MESSAGE));
        }

        $sameContactRows = CenterUser::findSameContactLocked($center->id, $user->contact);
        $unlinkedCenterUser = $sameContactRows->first(fn (CenterUser $centerUser) => $centerUser->user_id === null);

        if ($unlinkedCenterUser) {
            $unlinkedCenterUser->update(['user_id' => $user->id, 'linked_at' => now()->toDateTimeString()]);

            return $unlinkedCenterUser;
        }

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
