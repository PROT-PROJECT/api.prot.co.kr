<?php

namespace App\Console\Commands;

use App\Models\Admin;
use Illuminate\Console\Command;

class ResetAdminTotp extends Command
{
    protected $signature = 'admin:totp-reset {email : 관리자 이메일}';

    protected $description = '휴대폰을 잃은 관리자의 2단계 인증을 해제한다';

    public function handle(): int
    {
        $count = Admin::query()->where('email', $this->argument('email'))
            ->toBase()->update(['totp_secret' => null, 'totp_confirmed_at' => null, 'totp_last_step' => null]);

        if ($count === 0) {
            $this->error('관리자를 찾을 수 없습니다.');

            return self::FAILURE;
        }

        $this->info('2단계 인증을 해제했습니다. 이제 비밀번호로 로그인할 수 있습니다.');

        return self::SUCCESS;
    }
}
