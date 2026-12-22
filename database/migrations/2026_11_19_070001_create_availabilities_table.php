<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 트레이너 가능시간. 수정, 삭제 화면이 없고 다른 표가 가리키지 않아 soft delete 를 두지 않는다
        Schema::create('availabilities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trainer_id')->constrained('trainers');
            // 이 가능시간을 연 센터 (등록할 때 트레이너의 지금 센터)
            $table->foreignId('center_id')->constrained('centers');
            // MON ~ SUN (HOLIDAY 는 받지 않는다)
            $table->string('day');
            // HH:MM 글자로 저장하고 글자끼리 비교한다. end_time 은 24:00 까지 받는다
            $table->string('start_time', 5);
            $table->string('end_time', 5);
            // repeat 은 MySQL 예약어라 이름을 바꿨다
            $table->string('repeat_type');
            // 예약 단위(분). 시작 시각 간격이다
            $table->unsignedInteger('slot_minutes');
            // 첫 날짜는 서버가 정한다. 이번 주만은 첫 날짜와 종료일이 같다
            $table->date('started_on');
            $table->date('ended_on');
            $table->timestamps();

            $table->index(['trainer_id', 'day']);
            $table->index(['center_id', 'trainer_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('availabilities');
    }
};
