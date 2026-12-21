<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\ConsultationPurpose;
use App\Enums\ConsultationStatus;
use App\Enums\NotificationType;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\ConsultationRequest;
use App\Http\Resources\ConsultationResource;
use App\Models\Center;
use App\Models\Consultation;
use App\Services\Notifier;
use Closure;
use Illuminate\Support\Facades\DB;

class ConsultationController extends ApiController
{
    public function index(ConsultationRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $consultations = Consultation::query()
            ->where('center_id', $center->id)
            ->filterBy($request->validated())
            ->with('centerUser.user')
            ->latest()
            ->latest('id')
            ->paginate($request->per_page ?? 10);

        return ConsultationResource::collection($consultations);
    }

    public function counts(ConsultationRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $groups = Consultation::query()
            ->where('center_id', $center->id)
            ->filterBy($request->validated())
            ->selectRaw('status, purpose, count(*) as count')
            ->groupBy('status', 'purpose')
            ->get();

        $countOf = fn (string $column, string $value) => (int) $groups->where($column, $value)->sum('count');

        return $this->success([
            'total' => (int) $groups->sum('count'),
            'statuses' => collect(ConsultationStatus::getValues())->mapWithKeys(fn (string $status) => [$status => $countOf('status', $status)])->all(),
            'purposes' => collect(ConsultationPurpose::getValues())->mapWithKeys(fn (string $purpose) => [$purpose => $countOf('purpose', $purpose)])->all(),
        ]);
    }

    public function calendar(ConsultationRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $consultations = Consultation::query()
            ->where('center_id', $center->id)
            ->filterBy($request->safe()->only(['status', 'purpose', 'word']))
            ->occupyingSlot()
            ->whereWithinDays('visited_at', $request->started_at, $request->ended_at)
            ->with('centerUser.user')
            ->orderBy('visited_at')
            ->orderBy('id')
            ->get();

        return ConsultationResource::collection($consultations);
    }

    public function accept(Consultation $consultation)
    {
        return $this->answer($consultation, function (Consultation $pendingConsultation, Center $center) {
            if ($pendingConsultation->isPast()) {
                return '방문 시간이 지난 상담 신청은 수락할 수 없습니다.';
            }

            $pendingConsultation->update([
                'status' => ConsultationStatus::ACCEPTED,
                'answered_at' => now()->format('Y-m-d H:i:s'),
            ]);

            Notifier::send([$pendingConsultation->centerUser->user], NotificationType::CONSULTATION_ACCEPTED, $center->name, '상담 신청이 수락됐어요', $pendingConsultation);

            return null;
        });
    }

    public function reject(ConsultationRequest $request, Consultation $consultation)
    {
        return $this->answer($consultation, function (Consultation $pendingConsultation, Center $center) use ($request) {
            $pendingConsultation->update([
                'status' => ConsultationStatus::REJECTED,
                'reject_reason' => $request->reject_reason,
                'answered_at' => now()->format('Y-m-d H:i:s'),
            ]);

            Notifier::send([$pendingConsultation->centerUser->user], NotificationType::CONSULTATION_REJECTED, $center->name, "상담 신청이 반려됐어요. {$request->reject_reason}", $pendingConsultation);

            return null;
        });
    }

    private function answer(Consultation $consultation, Closure $answer)
    {
        $center = $this->getCurrentCenterOrFail();

        if ($consultation->center_id !== $center->id) {
            return $this->failed(Consultation::NOT_MY_CENTER_MESSAGE);
        }

        $result = DB::transaction(function () use ($consultation, $center, $answer) {
            $pendingConsultation = Consultation::query()->lockForUpdate()->findOrFail($consultation->id);

            if ($pendingConsultation->status !== ConsultationStatus::PENDING) {
                return Consultation::ALREADY_ANSWERED_MESSAGE;
            }

            return $answer($pendingConsultation, $center) ?? $pendingConsultation;
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(ConsultationResource::make($result->load('centerUser.user')));
    }
}
