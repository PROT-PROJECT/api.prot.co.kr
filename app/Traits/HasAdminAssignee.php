<?php

namespace App\Traits;

use App\Models\Admin;
use App\Models\AdminAccessLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

trait HasAdminAssignee
{
    abstract public function isOpenCase(): bool;

    abstract public function getClosedCaseAssignMessage(): string;

    abstract public function getAdminAccessTarget(): string;

    public function assignAdmin(int $adminId): ?string
    {
        return DB::transaction(function () use ($adminId) {
            $assignee = Admin::query()->lockForUpdate()->find($adminId);

            if ($assignee === null) {
                return Admin::NOT_FOUND_MESSAGE;
            }

            if (!$assignee->canTakeCase()) {
                return Admin::SETTLEMENT_ASSIGNEE_MESSAGE;
            }

            $lockedCase = static::query()->lockForUpdate()->findOrFail($this->id);

            if (!$lockedCase->isOpenCase()) {
                return $lockedCase->getClosedCaseAssignMessage();
            }

            $lockedCase->update(['assigned_admin_id' => $assignee->id]);

            return null;
        });
    }

    public function recordOriginalAccess(Admin $admin, string $purpose, string $reason): ?string
    {
        $rejectedMessage = $this->getOriginalRejectedMessage($admin);

        if ($rejectedMessage === null) {
            AdminAccessLog::record($admin, $this->getAdminAccessTarget(), $this->id, $purpose, $reason);
        }

        return $rejectedMessage;
    }

    public function canViewOriginalBy(Admin $admin): bool
    {
        return $this->assigned_admin_id === $admin->id && $this->isOpenCase();
    }

    public function getOriginalRejectedMessage(Admin $admin): ?string
    {
        if ($this->assigned_admin_id !== $admin->id) {
            return Admin::NOT_ASSIGNED_MESSAGE;
        }

        return $this->isOpenCase() ? null : Admin::CLOSED_CASE_MESSAGE;
    }

    public function scopeWhereAssignee(Builder $query, string $assignee, Admin $admin): void
    {
        match ($assignee) {
            Admin::ASSIGNEE_ME => $query->where($query->qualifyColumn('assigned_admin_id'), $admin->id),
            Admin::ASSIGNEE_NONE => $query->whereNull($query->qualifyColumn('assigned_admin_id')),
        };
    }

    public function assignedAdmin()
    {
        return $this->belongsTo(Admin::class, 'assigned_admin_id')->withTrashed();
    }
}
