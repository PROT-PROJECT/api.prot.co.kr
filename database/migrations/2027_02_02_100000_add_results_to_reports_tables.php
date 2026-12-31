<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * 후기 신고도 대화 신고처럼 처리 결과, 처리 사유, 이의제기를 남기고, 대화 신고에는 처리 사유 칸을 더한다.
 * 처리를 마친 후기는 다시 신고할 수 있어 unique 를 푼다 (처리 전 중복은 서버가 후기 행을 잠그고 막는다).
 * 후기를 지워도 신고와 처리 기록은 남긴다 (review_id 를 비운다). review_id 가 비고 handled_at 이 빈 신고는 후기가 삭제되어 끝난 것으로 본다
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('conversation_reports', function (Blueprint $table) {
            $table->string('result_reason', 1000)->nullable();
            $table->string('appeal_result_reason', 1000)->nullable();
        });

        Schema::table('review_reports', function (Blueprint $table) {
            $table->dateTime('first_checked_at')->nullable();
            $table->dateTime('handled_at')->nullable();
            $table->string('result_message', 1000)->nullable();
            $table->string('result_reason', 1000)->nullable();
            $table->dateTime('result_notified_at')->nullable();
            $table->string('appeal_reason', 1000)->nullable();
            $table->dateTime('appealed_at')->nullable();
            $table->string('appeal_result_message', 1000)->nullable();
            $table->string('appeal_result_reason', 1000)->nullable();
            $table->dateTime('appeal_result_notified_at')->nullable();
            // MySQL 은 외래 키가 쓰는 인덱스를 지울 수 없어 unique 를 풀기 전에 만든다
            $table->index('review_id');
        });

        Schema::table('review_reports', function (Blueprint $table) {
            $table->dropUnique(['review_id', 'user_id']);
            $table->dropUnique(['review_id', 'trainer_id']);
            $table->dropForeign(['review_id']);
        });

        Schema::table('review_reports', function (Blueprint $table) {
            $table->unsignedBigInteger('review_id')->nullable()->change();
            $table->foreign('review_id')->references('id')->on('reviews')->nullOnDelete();
        });
    }

    // 되돌리면 지운 후기의 신고와 같은 사람의 거듭 신고(먼저 한 것만 남긴다)는 지운다
    public function down(): void
    {
        DB::table('review_reports')->whereNull('review_id')->delete();
        $first = DB::table('review_reports')->selectRaw('min(id) as id')->groupBy('review_id', 'user_id', 'trainer_id')->pluck('id');
        DB::table('review_reports')->whereNotIn('id', $first)->delete();

        Schema::table('review_reports', function (Blueprint $table) {
            $table->dropForeign(['review_id']);
        });

        Schema::table('review_reports', function (Blueprint $table) {
            $table->unsignedBigInteger('review_id')->nullable(false)->change();
            $table->foreign('review_id')->references('id')->on('reviews')->cascadeOnDelete();
            $table->unique(['review_id', 'user_id']);
            $table->unique(['review_id', 'trainer_id']);
            $table->dropIndex(['review_id']);
            $table->dropColumn(['first_checked_at', 'handled_at', 'result_message', 'result_reason', 'result_notified_at', 'appeal_reason', 'appealed_at', 'appeal_result_message', 'appeal_result_reason', 'appeal_result_notified_at']);
        });

        Schema::table('conversation_reports', function (Blueprint $table) {
            $table->dropColumn(['result_reason', 'appeal_result_reason']);
        });
    }
};
