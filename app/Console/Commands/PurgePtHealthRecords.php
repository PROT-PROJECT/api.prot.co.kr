<?php

namespace App\Console\Commands;

use App\Models\PtHealthRecord;
use Illuminate\Console\Command;

class PurgePtHealthRecords extends Command
{
    protected $signature = 'pt-health:purge';

    protected $description = '계약이 끝났거나 회원이 탈퇴한 PT 건강정보를 지운다';

    public function handle(): void
    {
        PtHealthRecord::query()
            ->whereDoesntHave('ptTicket', fn ($query) => $query->inContract()->whereHas('centerUser.user'))
            ->delete();
    }
}
