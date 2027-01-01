<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 회원 계약서 전자서명 (Spring 전용 기능). 세 표 모두 줄을 고치지 않고 쌓는다. 서명할 때 member_contracts 의 서명 칸만 한 번 채운다
return new class extends Migration
{
    public function up(): void
    {
        // 본사가 등록하는 표준 양식. 본문의 {{이름}} 칸은 발행할 때 채운다
        Schema::create('contract_templates', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20); // MEMBERSHIP, PT
            $table->string('version', 20);
            $table->string('title', 100);
            $table->longText('body');
            $table->foreignId('admin_id')->nullable();
            $table->timestamps();

            $table->unique(['type', 'version']);
        });

        // 상품에 연결한 계약 조건. 상품의 지금 조건은 가장 마지막 줄이다
        Schema::create('product_contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->string('product_type', 20); // MEMBERSHIP, PT
            $table->unsignedBigInteger('product_id');
            $table->foreignId('template_id')->nullable()->constrained('contract_templates'); // 비면 헬스장 자체 양식
            $table->longText('pages')->nullable(); // 자체 양식의 쪽 그림 (JSON 배열)
            $table->text('terms')->nullable(); // 대표가 적은 양식 칸의 값 (JSON)
            $table->boolean('is_used')->default(true); // 0 이면 계약서 사용 안 함
            $table->boolean('is_required')->default(false);
            $table->foreignId('owner_id');
            $table->timestamps();

            $table->index(['product_type', 'product_id']);
        });

        // 회원 한 명의 계약서. 이용권마다 하나
        Schema::create('member_contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->foreignId('center_user_id')->constrained('center_users');
            // 이용권을 지워도 서명본은 남아야 해서 외래 키를 걸지 않는다
            $table->unsignedBigInteger('membership_id')->nullable()->unique();
            $table->unsignedBigInteger('pt_ticket_id')->nullable()->unique();
            $table->foreignId('product_contract_id')->constrained('product_contracts');
            $table->boolean('is_required');
            $table->string('title', 100);
            $table->longText('body'); // 채운 본문 (자체 양식은 요약)
            $table->text('summary'); // 판매자, 회원, 상품, 금액, 기간 (JSON)
            $table->string('document_hash', 64);
            $table->foreignId('seller_owner_id');
            $table->dateTime('signed_at')->nullable();
            $table->string('signer_name', 50)->nullable();
            $table->string('sign_method', 10)->nullable(); // APP, CENTER
            $table->longText('signature')->nullable(); // PNG data URL
            $table->string('signer_ip', 45)->nullable();
            $table->string('signer_agent', 255)->nullable();
            $table->foreignId('witness_owner_id')->nullable(); // 센터에서 받은 서명을 확인한 대표
            $table->timestamps();

            $table->index(['center_user_id', 'signed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_contracts');
        Schema::dropIfExists('product_contracts');
        Schema::dropIfExists('contract_templates');
    }
};
