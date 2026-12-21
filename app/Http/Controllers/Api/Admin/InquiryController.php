<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\InquiryRequest;
use App\Http\Resources\InquiryResource;
use App\Models\Inquiry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class InquiryController extends ApiController
{
    public function index(InquiryRequest $request)
    {
        $query = Inquiry::query()
            ->with(['centerUser', 'assignedAdmin'])
            ->when($request->filled('center_id'), function (Builder $query) use ($request) {
                $query->where('center_id', $request->center_id);
            })
            ->when($request->filled('assignee'), function (Builder $query) use ($request) {
                $query->whereAssignee($request->assignee, auth()->user());
            })
            ->filterBy($request->validated())
            ->whereWithinDays('created_at', $request->started_at, $request->ended_at);

        $this->sortByRequest($query, $request);

        return InquiryResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(Inquiry $inquiry)
    {
        return $this->success(InquiryResource::make($inquiry->load(['center', 'centerUser', 'assignedAdmin'])));
    }

    public function assign(InquiryRequest $request, Inquiry $inquiry)
    {
        $rejectedMessage = $inquiry->assignAdmin($request->admin_id);

        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        return $this->success(InquiryResource::make($inquiry->refresh()->load(['center', 'centerUser', 'assignedAdmin'])));
    }

    public function original(InquiryRequest $request, Inquiry $inquiry)
    {
        $rejectedMessage = $inquiry->recordOriginalAccess(auth()->user(), $request->reason);

        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        return $this->success(InquiryResource::make($inquiry->load(['center', 'centerUser', 'assignedAdmin'])));
    }

    public function update(InquiryRequest $request, Inquiry $inquiry)
    {
        $updatedInquiry = DB::transaction(function () use ($request, $inquiry) {
            $lockedInquiry = Inquiry::query()->lockForUpdate()->findOrFail($inquiry->id);
            $answer = $request->answer;

            $lockedInquiry->update([
                'type' => $request->type,
                'title' => $request->title,
                'description' => $request->description,
                'answer' => $answer,
                'answered_at' => $answer === null ? null : ($lockedInquiry->answered_at ?? now()->format('Y-m-d H:i:s')),
            ]);

            return $lockedInquiry;
        });

        return $this->success(InquiryResource::make($updatedInquiry->refresh()->load(['center', 'centerUser', 'assignedAdmin'])));
    }

    public function destroy(InquiryRequest $request)
    {
        DB::transaction(function () use ($request) {
            Inquiry::query()->whereIn('id', $request->ids)->get()->each(fn (Inquiry $inquiry) => $inquiry->delete());
        });

        return $this->success();
    }
}
