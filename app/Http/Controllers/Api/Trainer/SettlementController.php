<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\LessonStatus;
use App\Http\Controllers\Api\ApiController;
use App\Models\Lesson;
use App\Models\Payment;

class SettlementController extends ApiController
{
    public function index()
    {
        $center = auth()->user()->getCurrentCenter();

        if ($center === null) {
            return $this->success([
                'lesson_count' => 0,
                'payment_count' => 0,
                'settlement_amount' => 0,
            ]);
        }

        $monthStartedAt = now()->startOfMonth()->format('Y-m-d H:i:s');
        $monthEndedAt = now()->endOfMonth()->format('Y-m-d H:i:s');

        $lessonSummary = Lesson::query()
            ->join('pt_tickets', 'pt_tickets.id', '=', 'lessons.pt_ticket_id')
            ->where('lessons.trainer_id', auth()->id())
            ->where('lessons.center_id', $center->id)
            ->where('lessons.status', LessonStatus::COMPLETED)
            ->whereBetween('lessons.scheduled_started_at', [$monthStartedAt, $monthEndedAt])
            ->selectRaw('count(*) as lesson_count')
            ->selectRaw('coalesce(sum((pt_tickets.price - pt_tickets.price % pt_tickets.lesson_count) / pt_tickets.lesson_count), 0) as settlement_amount')
            ->toBase()
            ->first();

        $paymentCount = Payment::query()
            ->where('trainer_id', auth()->id())
            ->where('center_id', $center->id)
            ->paidWithin(today()->startOfMonth()->toDateString(), today()->endOfMonth()->toDateString())
            ->count();

        return $this->success([
            'lesson_count' => (int) $lessonSummary->lesson_count,
            'payment_count' => $paymentCount,
            'settlement_amount' => (int) $lessonSummary->settlement_amount,
        ]);
    }
}
