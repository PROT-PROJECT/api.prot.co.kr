<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\AdminRequest;
use App\Http\Resources\AdminResource;
use App\Models\Admin;
use App\Models\AdminActivityLog;
use App\Utils\Constants;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class AdminController extends ApiController
{
    public function index(AdminRequest $request)
    {
        $query = Admin::query()
            ->when($request->filled('role'), function (Builder $query) use ($request) {
                $query->where('role', $request->role);
            })
            ->when($request->filled('word'), function (Builder $query) use ($request) {
                $query->where(fn (Builder $wordQuery) => $wordQuery
                    ->where('name', 'like', '%' . $request->word . '%')
                    ->orWhere('email', 'like', '%' . $request->word . '%'));
            });

        $this->sortByRequest($query, $request);

        return AdminResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function store(AdminRequest $request)
    {
        if (Admin::withTrashed()->where('email', $request->email)->exists()) {
            return $this->failed(Admin::DUPLICATE_EMAIL_MESSAGE);
        }

        $admin = DB::transaction(function () use ($request) {
            $admin = Admin::query()->create($request->validated());
            AdminActivityLog::record(AdminActivityLog::ADMIN_CREATED, auth()->id(), $admin->id, null, $admin->role);

            return $admin;
        });

        return $this->success(AdminResource::make($admin));
    }

    public function show(Admin $admin)
    {
        return $this->success(AdminResource::make($admin));
    }

    public function update(AdminRequest $request, Admin $admin)
    {
        if ($admin->is(auth()->user()) && $request->filled('role') && $request->role !== $admin->role) {
            return $this->failed(Admin::SELF_ROLE_MESSAGE);
        }

        $rejectedMessage = DB::transaction(function () use ($request, $admin) {
            $lockedAdmins = Admin::lockForAccountChange(auth()->user(), [$admin->id]);

            if ($lockedAdmins === null) {
                return Constants::FORBIDDEN_MESSAGE;
            }

            $lockedAdmin = $lockedAdmins->find($admin->id);

            if ($lockedAdmin === null) {
                return Admin::NOT_FOUND_MESSAGE;
            }

            $oldRole = $lockedAdmin->role;

            $lockedAdmin->update([
                'name' => $request->name,
                ...($request->filled('role') ? ['role' => $request->role] : []),
                ...($request->filled('password') ? ['password' => $request->password, 'password_changed_at' => now()] : []),
            ]);

            if ($lockedAdmin->role !== $oldRole) {
                AdminActivityLog::record(AdminActivityLog::ROLE_CHANGED, auth()->id(), $lockedAdmin->id, $oldRole, $lockedAdmin->role);
            }

            if ($request->filled('password')) {
                AdminActivityLog::record(AdminActivityLog::PASSWORD_CHANGED, auth()->id(), $lockedAdmin->id);
            }

            if (!$lockedAdmin->canTakeCase()) {
                Admin::releaseOpenCases([$lockedAdmin->id]);
            }

            return null;
        });

        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        return $this->success(AdminResource::make($admin->refresh()));
    }

    public function destroy(AdminRequest $request)
    {
        if (collect($request->ids)->contains(fn ($id) => (int) $id === auth()->id())) {
            return $this->failed(Admin::SELF_DESTROY_MESSAGE);
        }

        $rejectedMessage = DB::transaction(function () use ($request) {
            $lockedAdmins = Admin::lockForAccountChange(auth()->user(), $request->ids);

            if ($lockedAdmins === null) {
                return Constants::FORBIDDEN_MESSAGE;
            }

            Admin::releaseOpenCases($lockedAdmins->modelKeys());
            $lockedAdmins->each->delete();
            $lockedAdmins->each(fn (Admin $admin) => AdminActivityLog::record(AdminActivityLog::ADMIN_DELETED, auth()->id(), $admin->id, $admin->role));

            return null;
        });

        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        return $this->success();
    }
}
