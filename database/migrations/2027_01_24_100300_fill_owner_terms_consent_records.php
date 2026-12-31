<?php

use App\Enums\ConsentDocument;
use App\Models\Owner;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /*
     * 대표가 가입할 때 동의한 파트너 이용약관을 동의 기록에 옮긴다 (약관 개정 안내, 재동의가 이 기록을 본다).
     * 회원, 트레이너를 옮긴 2026_12_18_400001 과 같이 버전은 비워 둔다 (버전을 남기기 전의 동의)
     */
    public function up(): void
    {
        $now = now()->format('Y-m-d H:i:s');

        DB::table('consent_records')->insertUsing(
            ['account_type', 'account_id', 'document', 'agreed_at', 'created_at', 'updated_at'],
            DB::table('owners')
                ->selectRaw('?, id, ?, terms_agreed_at, ?, ?', [(new Owner())->getMorphClass(), ConsentDocument::OWNER_TERMS, $now, $now])
                ->whereNotNull('terms_agreed_at')
                ->whereNull('deleted_at'),
        );
    }

    public function down(): void
    {
        DB::table('consent_records')->where('account_type', (new Owner())->getMorphClass())->where('document', ConsentDocument::OWNER_TERMS)->delete();
    }
};
