<?php

namespace App\Http\Controllers\Api;

use App\Enums\ConsentDocument;
use App\Models\PtTicket;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// 지점이 요청한 기존 이용권의 취소 규정 변경. 답하지 않거나 거절하면 기존 규정이 유지된다
class CancelRuleChangeController extends ApiController
{
    public function index()
    {
        $tickets = $this->myTickets()->whereNotNull('cancel_change')->with('center')->alive()->orderBy('id')->get();

        return $this->success($tickets->filter(fn (PtTicket $ticket) => !isset($ticket->cancel_change['answered_at']))->values()->map(fn (PtTicket $ticket) => [
            'pt_ticket_id' => $ticket->id,
            'name' => $ticket->name,
            'center_name' => $ticket->center->name,
            'center_contact' => $ticket->center->contact,
            'current' => ['cancel_policy' => $ticket->cancel_policy, 'cancel_hours' => $ticket->cancel_hours, 'is_restorable' => (int) $ticket->is_restorable],
            'change' => $ticket->cancel_change,
        ]));
    }

    public function update(Request $request, int $ptTicket)
    {
        $request->validate(['is_agreed' => ['required', 'boolean']]);
        $isAgreed = $request->boolean('is_agreed');

        $isAnswered = DB::transaction(function () use ($ptTicket, $isAgreed) {
            $ticket = $this->myTickets()->lockForUpdate()->find($ptTicket);

            if ($ticket?->cancel_change === null || isset($ticket->cancel_change['answered_at'])) {
                return false;
            }

            $ticket->update(['cancel_change' => [...$ticket->cancel_change, 'is_agreed' => (int) $isAgreed, 'answered_at' => now()->format('Y-m-d H:i:s')]]);
            if ($isAgreed) {
                auth()->user()->recordConsent(ConsentDocument::PT_CANCEL_RULE, $ticket->center_id);
            }

            return true;
        });

        if (!$isAnswered) {
            return $this->failed('답할 수 있는 변경 요청이 없습니다.');
        }

        return $this->success();
    }

    private function myTickets()
    {
        return PtTicket::query()->whereHas('centerUser', fn ($query) => $query->where('user_id', auth()->id()));
    }
}
