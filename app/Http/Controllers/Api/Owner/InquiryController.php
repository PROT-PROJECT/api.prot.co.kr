<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\NotificationType;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\InquiryRequest;
use App\Http\Resources\InquiryResource;
use App\Models\Inquiry;
use App\Services\Notifier;
use Illuminate\Support\Facades\DB;

class InquiryController extends ApiController
{
    public function summary()
    {
        $center = $this->getCurrentCenterOrFail();

        return $this->success([
            'total_count' => Inquiry::query()->where('center_id', $center->id)->count(),
            'pending_count' => Inquiry::countPendingOf($center->id),
        ]);
    }

    public function index(InquiryRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $inquiries = Inquiry::query()
            ->where('center_id', $center->id)
            ->filterBy($request->safe()->only(['status']))
            ->with('centerUser.user')
            ->latest()
            ->latest('id')
            ->paginate($request->per_page ?? 10);

        return InquiryResource::collection($inquiries);
    }

    public function show(Inquiry $inquiry)
    {
        $center = $this->getCurrentCenterOrFail();

        if ($inquiry->center_id !== $center->id) {
            return $this->failed(Inquiry::NOT_MY_CENTER_SHOW_MESSAGE);
        }

        return $this->success(InquiryResource::make($inquiry->load('centerUser.user')));
    }

    public function answer(InquiryRequest $request, Inquiry $inquiry)
    {
        $center = $this->getCurrentCenterOrFail();

        if ($inquiry->center_id !== $center->id) {
            return $this->failed(Inquiry::NOT_MY_CENTER_ANSWER_MESSAGE);
        }

        $centerUser = $inquiry->load('centerUser.user')->centerUser;

        $result = DB::transaction(function () use ($request, $inquiry, $center, $centerUser) {
            $pendingInquiry = Inquiry::query()->lockForUpdate()->findOrFail($inquiry->id);

            if ($pendingInquiry->answered_at !== null) {
                return Inquiry::ALREADY_ANSWERED_MESSAGE;
            }

            $pendingInquiry->update([
                'answer' => $request->answer,
                'answered_at' => now()->format('Y-m-d H:i:s'),
            ]);

            if (!$centerUser->trashed()) {
                Notifier::send([$centerUser->user], NotificationType::INQUIRY_ANSWERED, $center->name, Inquiry::ANSWERED_NOTIFICATION_MESSAGE, $pendingInquiry);
            }

            return $pendingInquiry;
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(InquiryResource::make($result->refresh()->load('centerUser.user')));
    }
}
