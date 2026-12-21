<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\UserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class UserController extends ApiController
{
    public function index(UserRequest $request)
    {
        $query = User::query()
            ->with('center')
            ->when($request->filled('status'), fn (Builder $statusQuery) => $statusQuery->whereAdminStatus($request->status))
            ->when($request->filled('withdraw_reason'), fn (Builder $reasonQuery) => $reasonQuery->onlyTrashed()->where('withdraw_reason', $request->withdraw_reason));

        $this->filterAccounts($query, $request, ['nickname'], true);

        return UserResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(User $user)
    {
        return $this->success(UserResource::make($user->load(['center', 'consentRecords' => fn ($query) => $query->with('center')->latest('agreed_at')->latest('id')])));
    }

    public function update(UserRequest $request, User $user)
    {
        $user->update($request->validated());

        return $this->success(UserResource::make($user->load('center')));
    }

    public function updateSuspension(UserRequest $request, User $user)
    {
        $rejectedMessage = $user->changeSuspension($request->boolean('is_suspended'));

        return $rejectedMessage ? $this->failed($rejectedMessage) : $this->success();
    }

    public function destroy(UserRequest $request)
    {
        User::query()
            ->whereIn('id', $request->ids)
            ->get()
            ->each(fn (User $user) => $user->withdraw(null));

        return $this->success();
    }
}
