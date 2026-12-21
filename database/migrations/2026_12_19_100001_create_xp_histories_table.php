<?php

use App\Enums\XpReason;
use App\Services\MemberGrowth;
use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('xp_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->string('reason');
            $table->unsignedInteger('xp');
            $table->foreignId('check_in_id')->nullable()->constrained('check_ins')->nullOnDelete();
            $table->date('earned_on');
            $table->timestamps();

            $table->index(['user_id', 'earned_on']);
        });

        $now = now()->format('Y-m-d H:i:s');
        $today = today();

        DB::table('users')
            ->where(fn ($query) => $query->where('xp', '>', 0)->orWhere('attendance_count', '>', 0))
            ->orderBy('id')
            ->chunkById(500, function (Collection $users) use ($now, $today) {
                $weekCheckIns = $this->getWeekFirstCheckIns($users->pluck('id'), $today);
                $rows = [];

                foreach ($users as $user) {
                    $savedXp = $user->xp > 0 ? (int) $user->xp : $user->attendance_count * MemberGrowth::CHECK_IN_XP;
                    $weekRows = $weekCheckIns->has($user->id)
                        ? MemberGrowth::getRewardRows($user->id, $weekCheckIns->get($user->id), MemberGrowth::getAttendanceDates($user->id))
                        : collect();
                    $weekXp = (int) $weekRows->sum('xp');

                    if ($savedXp > $weekXp) {
                        $rows[] = [
                            'user_id' => $user->id,
                            'reason' => XpReason::MIGRATION,
                            'xp' => $savedXp - $weekXp,
                            'check_in_id' => null,
                            'earned_on' => $today->toDateString(),
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }

                    array_push($rows, ...$weekRows->all());

                    $totalXp = max($savedXp, $weekXp);

                    if ((int) $user->xp !== $totalXp) {
                        DB::table('users')->where('id', $user->id)->update(['xp' => $totalXp]);
                    }
                }

                collect($rows)->chunk(500)->each(fn (Collection $chunk) => DB::table('xp_histories')->insert($chunk->values()->all()));
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('xp_histories');
    }

    private function getWeekFirstCheckIns(Collection $userIds, Carbon $today): Collection
    {
        return DB::table('check_ins')
            ->join('center_users', 'center_users.id', '=', 'check_ins.center_user_id')
            ->whereIn('center_users.user_id', $userIds)
            ->whereBetween('check_ins.checked_in_on', [$today->copy()->startOfWeek(Carbon::MONDAY)->toDateString(), $today->toDateString()])
            ->orderBy('check_ins.checked_in_at')
            ->orderBy('check_ins.id')
            ->get(['center_users.user_id', 'check_ins.id', 'check_ins.checked_in_on', 'check_ins.checked_in_at'])
            ->groupBy('user_id')
            ->map(fn (Collection $checkIns) => $checkIns->unique(fn ($checkIn) => Carbon::parse($checkIn->checked_in_on)->toDateString())->values());
    }
};
