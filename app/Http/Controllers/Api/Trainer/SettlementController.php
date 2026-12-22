<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\LessonStatus;
use App\Http\Controllers\Api\ApiController;
use App\Models\Lesson;
use App\Models\Payment;

/*
 * 트레이너 이번달 PT 현황의 요약 카드 (총 PT, 결제, 예상 정산). 트레이너 홈 이번달 요약 카드(03)도 lesson_count 를 쓴다.
 * 지금 센터만, 이번달 1일 ~ 말일만 센다. 달을 고르는 칸이 없어 요청 값을 받지 않는다 (정해야할것 10-B7)
 */
class SettlementController extends ApiController
{
    /** 정산 금액은 그 달 완료 수업마다 이용권의 회당 금액(가격 / 총 횟수, 원 아래 버림)을 더한 값이고 수수료는 없다 (정해야할것 00-15)
     */
    public function index()
    {
        $center = auth()->user()->getCurrentCenter();

        // 홈 요약 카드도 이 값을 그려서 지금 센터가 없는 트레이너에게도 0 으로 돌려준다
        if ($center === null) {
            return $this->success([
                'lesson_count' => 0,
                'payment_count' => 0,
                'settlement_amount' => 0,
            ]);
        }

        $monthStartedAt = now()->startOfMonth()->format('Y-m-d H:i:s');
        $monthEndedAt = now()->endOfMonth()->format('Y-m-d H:i:s');

        /*
         * 환불한 이용권과 지운 이용권의 완료 수업도 넣는다. 조인한 표에는 SoftDeletes 범위가 걸리지 않는다.
         * 회당 금액은 MySQL, SQLite 모두 정수로 나오게 나머지를 빼고 나눈다
         */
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

        // 환불한 결제도 센다 (결제 내역 행 수와 같다)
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
