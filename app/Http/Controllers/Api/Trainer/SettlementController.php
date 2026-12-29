<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\LessonStatus;
use App\Http\Controllers\Api\ApiController;
use App\Models\Lesson;
use App\Models\Payment;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/*
 * 트레이너 이번달 PT 현황의 요약 카드 (총 PT, 결제, 예상 정산). 트레이너 홈 이번달 요약 카드(03)도 lesson_count 를 쓴다.
 * 지금 센터만, 이번달 1일 ~ 말일만 센다. 달을 고르는 칸이 없어 요청 값을 받지 않는다 (정해야할것 10-B7)
 */
class SettlementController extends ApiController
{
    /** 정산 금액은 그 달에 차감한 수업(진행, 기한 후 취소, 노쇼)마다 회당 단가(가격 / 총 횟수) x 지급률을 더해 월 합계에서 한 번만 원 단위로 반올림한다.
     * 회원 확인 대기, 이의, 대표가 보류한 수업과 이미 마감해 확정한 수업은 뺀다. 지급률을 정하지 않았으면 100% 다. lesson_count 는 끝낸 수업 수다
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

        $monthLessons = fn () => Lesson::query()
            ->where('lessons.trainer_id', auth()->id())
            ->where('lessons.center_id', $center->id)
            ->whereBetween('lessons.scheduled_started_at', [$monthStartedAt, $monthEndedAt]);

        $lessonCount = $monthLessons()->where('lessons.status', LessonStatus::COMPLETED)->count();

        $payRate = DB::table('trainer_pay_settings')->where('center_id', $center->id)->where('trainer_id', auth()->id())->value('pay_rate') ?? 100;

        // 환불한 이용권과 지운 이용권의 수업도 넣는다. 조인한 표에는 SoftDeletes 범위가 걸리지 않는다
        $ticketRows = $monthLessons()
            ->deducted()
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('settlement_holds')->whereColumn('settlement_holds.lesson_id', 'lessons.id'))
            // 확정한 수업의 날짜를 이번달로 옮겨도 다시 세지 않는다
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('settlement_items')->whereColumn('settlement_items.lesson_id', 'lessons.id'))
            ->join('pt_tickets', 'pt_tickets.id', '=', 'lessons.pt_ticket_id')
            ->groupBy('pt_tickets.price', 'pt_tickets.lesson_count')
            ->selectRaw('pt_tickets.price, pt_tickets.lesson_count, count(*) as used_count')
            ->toBase()
            ->get();

        // 소수로 더하면 0.5 근처에서 1원이 달라질 수 있어 Spring 처럼 분수로 더한다
        $settlementAmount = $ticketRows
            ->reduce(fn (BigRational $sum, $row) => $sum->plus(BigRational::ofFraction($row->price * $row->used_count * $payRate, $row->lesson_count * 100)), BigRational::zero())
            ->toScale(0, RoundingMode::HalfUp)
            ->toInt();

        // 환불한 결제도 센다 (결제 내역 행 수와 같다)
        $paymentCount = Payment::query()
            ->where('trainer_id', auth()->id())
            ->where('center_id', $center->id)
            ->paidWithin(today()->startOfMonth()->toDateString(), today()->endOfMonth()->toDateString())
            ->count();

        return $this->success([
            'lesson_count' => $lessonCount,
            'payment_count' => $paymentCount,
            'settlement_amount' => $settlementAmount,
        ]);
    }
}
