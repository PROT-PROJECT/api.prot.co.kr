<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\AdminAccessLogRequest;
use App\Http\Resources\AdminAccessLogResource;
use App\Models\AdminAccessLog;
use Illuminate\Database\Eloquent\Builder;

class AdminAccessLogController extends ApiController
{
    public function index(AdminAccessLogRequest $request)
    {
        $query = AdminAccessLog::query()
            ->with('admin')
            ->when($request->filled('admin_id'), function (Builder $query) use ($request) {
                $query->where('admin_id', $request->admin_id);
            })
            ->when($request->filled('target_type'), function (Builder $query) use ($request) {
                $query->where('target_type', $request->target_type);
            })
            ->whereWithinDays('created_at', $request->started_at, $request->ended_at);

        $this->sortByRequest($query, $request);

        return AdminAccessLogResource::collection($query->paginate($request->per_page ?? 10));
    }
}
