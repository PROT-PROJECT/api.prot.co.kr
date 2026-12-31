<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\CenterTrainerStatus;
use App\Http\Controllers\Api\ApiController;
use App\Models\CenterTrainer;
use App\Models\PtHealthRecord;
use App\Models\User;
use Illuminate\Http\Request;

// 지정 트레이너의 PT 건강정보. 동의, 담당, 소속, 계약이 모두 살아 있을 때만 보고 쓴다
class PtHealthRecordController extends ApiController
{
    public function index(int $centerUser)
    {
        $records = $this->accessible()->whereHas('ptTicket', fn ($query) => $query->where('center_user_id', $centerUser))->with('ptTicket')->orderBy('pt_ticket_id')->get();

        return $this->success($records->map(function (PtHealthRecord $record) {
            PtHealthRecord::logAccess($record->pt_ticket_id, 'READ');

            return ['pt_ticket_id' => $record->pt_ticket_id, 'name' => $record->ptTicket->name, ...$record->only(PtHealthRecord::FIELDS)];
        }));
    }

    public function update(Request $request, int $ptTicket)
    {
        $data = $request->validate(array_fill_keys(PtHealthRecord::FIELDS, ['present', 'nullable', 'string', 'max:200']));

        $record = $this->accessible()->firstWhere('pt_ticket_id', $ptTicket);
        if (!$record) {
            return $this->failed('회원이 동의한 담당 트레이너만 기록할 수 있습니다.');
        }

        $record->update($data);
        PtHealthRecord::logAccess($ptTicket, 'WRITE');

        return $this->success();
    }

    private function accessible()
    {
        $trainerId = auth()->id();
        $centerIds = CenterTrainer::query()->where('trainer_id', $trainerId)->where('status', CenterTrainerStatus::ACTIVE)->pluck('center_id');

        return PtHealthRecord::query()
            ->where('trainer_id', $trainerId)
            ->whereIn('user_id', User::query()->select('id'))
            ->whereIn('center_id', $centerIds)
            ->whereHas('ptTicket', fn ($query) => $query->where('trainer_id', $trainerId)->inContract()
                // 명부 행이 남아 있고 건강정보의 회원과 이어져 있어야 한다
                ->whereHas('centerUser', fn ($centerUser) => $centerUser
                    ->whereNull('center_users.deleted_at')
                    ->whereColumn('center_users.user_id', 'pt_health_records.user_id')));
    }
}
