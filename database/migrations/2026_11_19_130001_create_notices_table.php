<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        /*
         * 공지, 이벤트. 대표가 센터 글로 쓰고 회원, 트레이너는 게시중 글만 읽는다.
         * 게시 상태(NoticeStatus)는 컬럼으로 두지 않고 published_at, ended_on 과 지금 시각으로 계산한다 (13 상태 흐름).
         * 조회 기록과 알림이 가리켜 soft delete 다
         */
        Schema::create('notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            // 작성한 대표. 관리자가 고쳐도 바뀌지 않는다
            $table->foreignId('owner_id')->constrained('owners');
            // 분류 NoticeType
            $table->string('type');
            // 제목 (최대 20자, 정해야할것 13-E)
            $table->string('title');
            // 본문. 에디터가 만든 HTML 이고 임시저장은 비어도 된다
            $table->longText('description')->nullable();
            // 게시 시각. 임시저장은 null, 게시중은 게시한 시각, 예약은 발행할 시각이다
            $table->dateTime('published_at')->nullable();
            // 기간. ended_on 당일까지 게시중이고 다음 날부터 종료다
            $table->date('started_on')->nullable();
            $table->date('ended_on')->nullable();
            // 상단 배너. 센터마다 임시저장과 종료를 뺀 배너 글은 최대 3개다 (정해야할것 13-D)
            $table->boolean('is_banner')->default(false);
            // 푸시 알림 발송과 보낸 시각. 한 글에 한 번만 보낸다 (정해야할것 13-G)
            $table->boolean('is_push')->default(false);
            $table->dateTime('pushed_at')->nullable();
            // 노출 대상 NoticeAudience 값 배열
            $table->json('audiences');
            $table->softDeletes();
            $table->timestamps();

            $table->index(['center_id', 'published_at']);
            $table->index(['center_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notices');
    }
};
