<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\UserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;

class UserController extends ApiController
{
    public function show()
    {
        return $this->success(UserResource::make(auth()->user()->load('center')));
    }

    public function update(UserRequest $request)
    {
        $user = User::query()->findOrFail(auth()->id());
        $nickname = $request->validated('nickname');

        if ($user->nickname !== $nickname) {
            $user->update([
                'nickname' => $nickname,
                'nickname_changed_at' => $user->nickname === null ? $user->nickname_changed_at : now()->format('Y-m-d H:i:s'),
            ]);
        }

        return $this->success(UserResource::make($user->load('center')));
    }

    public function agreeLocation()
    {
        auth()->user()->agreeLocationTerms();

        return $this->success(UserResource::make(auth()->user()->refresh()->load('center')));
    }

    public function destroy(UserRequest $request)
    {
        auth()->user()->withdraw($request->withdraw_reason);

        auth()->logout();

        return $this->success();
    }
}
