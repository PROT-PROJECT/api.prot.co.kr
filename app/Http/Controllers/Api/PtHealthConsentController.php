<?php

namespace App\Http\Controllers\Api;

use App\Enums\ConsentDocument;
use App\Models\PtHealthRecord;
use App\Models\PtTicket;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// 회원의 PT 건강정보 동의(법적문서 S09)와 담당자 변경 인계(S10). 동의하면 지금 담당 트레이너에게 열리고, 거절하거나 철회하면 기록을 지운다
class PtHealthConsentController extends ApiController
{
    public function index()
    {
        $tickets = $this->myTickets()->with(['center', 'trainer'])->inContract()->orderBy('id')->get();
        $records = PtHealthRecord::query()->whereIn('pt_ticket_id', $tickets->modelKeys())->get()->keyBy('pt_ticket_id');

        return $this->success($tickets->map(function (PtTicket $ticket) use ($records) {
            $record = $records->get($ticket->id);
            if ($record) {
                PtHealthRecord::logAccess($ticket->id, 'READ');
            }

            return [
                'pt_ticket_id' => $ticket->id,
                'name' => $ticket->name,
                'center_name' => $ticket->center->name,
                'center_contact' => $ticket->center->contact,
                'trainer_name' => $ticket->trainer?->name,
                'status' => $record === null ? 'NONE' : ($record->trainer_id === $ticket->trainer_id ? 'AGREED' : 'HANDOVER'),
                'record' => $record?->only(PtHealthRecord::FIELDS),
            ];
        })->values());
    }

    public function update(Request $request, int $ptTicket)
    {
        $request->validate(['is_agreed' => ['required', 'boolean']]);
        $isAgreed = $request->boolean('is_agreed');

        $isMine = DB::transaction(function () use ($ptTicket, $isAgreed) {
            $ticket = $this->myTickets()->inContract()->lockForUpdate()->find($ptTicket);
            if ($ticket === null || $ticket->trainer_id === null) {
                return false;
            }

            $user = auth()->user();
            $record = PtHealthRecord::query()->firstWhere('pt_ticket_id', $ticket->id);

            if ($isAgreed) {
                $record ??= new PtHealthRecord(['pt_ticket_id' => $ticket->id, 'user_id' => $user->id, 'center_id' => $ticket->center_id]);
                $record->fill(['trainer_id' => $ticket->trainer_id, 'consented_at' => now()->format('Y-m-d H:i:s')])->save();
                $user->recordConsent(ConsentDocument::PT_HEALTH, $ticket->center_id);
            } elseif ($record) {
                $record->delete();
                // 같은 지점의 다른 이용권에 동의가 남아 있으면 동의 내역은 그대로 둔다
                if (!PtHealthRecord::query()->where('user_id', $user->id)->where('center_id', $ticket->center_id)->exists()) {
                    $user->withdrawConsent(ConsentDocument::PT_HEALTH, $ticket->center_id);
                }
            }
            PtHealthRecord::logAccess($ticket->id, $isAgreed ? 'AGREE' : 'DELETE');

            return true;
        });

        if (!$isMine) {
            return $this->failed('동의할 수 있는 PT 이용권이 아닙니다.');
        }

        return $this->success();
    }

    private function myTickets()
    {
        return PtTicket::query()->whereHas('centerUser', fn ($query) => $query->where('user_id', auth()->id()));
    }
}
