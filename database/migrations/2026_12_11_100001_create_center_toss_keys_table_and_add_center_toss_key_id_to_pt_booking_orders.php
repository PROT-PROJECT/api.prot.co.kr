<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 센터마다 등록하는 토스페이먼츠 연동 키 (사용자 결정 12-11, 정해야할것 00-5). 프로티는 토스페이먼츠 협력사(유치업체)라 센터가 하위 가맹점으로 가입하고 결제 대금은 센터 계좌로 정산된다
// center_toss_keys: 대표가 대표 웹 설정에서 등록한 주문서형, 결제창형 연동 키. 센터마다 지우지 않은 행 하나를 쓰고, 다른 상점의 키로 바꾸거나 등록을 해제한 키는 지운 행으로 남긴다 (그 키로 받은 결제를 환불한다)
//   client_key: 클라이언트 키(gck). 결제위젯을 띄울 때 브라우저에 내려가는 값이다. secret_key: 시크릿 키(gsk). 암호화해 저장한다 (CenterTossKey 의 encrypted 캐스트)
// pt_booking_orders.center_toss_key_id: 그 주문을 결제한 키. 센터 키 없이 결제한 주문(로컬과 개발서버의 주문, 운영서버에서 이 기능 전에 만든 주문)은 null 이고 .env 의 TOSS_SECRET_KEY(토스 문서 테스트 키)로 조회하고 환불한다
return new class extends Migration {
    public function up(): void
    {
        Schema::create('center_toss_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->string('client_key', 100);
            $table->text('secret_key');
            $table->timestamps();
            $table->softDeletes();

            // 같은 상점의 키를 다시 등록하면 행을 새로 만들지 않고 그 행의 시크릿 키를 바꾼다
            $table->unique(['center_id', 'client_key']);
        });

        Schema::table('pt_booking_orders', function (Blueprint $table) {
            $table->foreignId('center_toss_key_id')->nullable()->after('center_id')->constrained('center_toss_keys');
        });
    }

    public function down(): void
    {
        Schema::table('pt_booking_orders', function (Blueprint $table) {
            $table->dropForeign(['center_toss_key_id']);
            $table->dropColumn('center_toss_key_id');
        });

        Schema::dropIfExists('center_toss_keys');
    }
};
