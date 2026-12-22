<?php

use App\Enums\SubscriptionStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// 센터가 프로티에 내는 월 이용요금의 구독 (고객 답 12-14). 센터마다 한 행이고 센터를 만들 때 같이 생긴다 (Center 생성 이벤트)
// 회원이 센터에 내는 PT 결제(payments, center_toss_keys)와는 다른 돈이라 표와 키를 나눈다
//   monthly_price: 월 이용요금의 공급가액(부가세 별도). 새 센터는 기본 금액(SUBSCRIPTION_DEFAULT_MONTHLY_PRICE)으로 만들고 프로티가 관리자 웹에서 바꾼다. null 이면 결제할 수 없다
//   scheduled_monthly_price, scheduled_price_on: 이용 중에 바꾼 금액과 그 금액을 처음 결제하는 날 (이용약관 제8조 5항, 30일 전 안내)
//   is_exempt: 결제 없이 이용하는 센터면 1 (앱 심사용 센터처럼 관리자가 켠 센터, 자동결제 키가 없는 서버에서 만든 센터)
//   customer_key: 토스페이먼츠에 주는 구매자 값(UUID). billing_key: 자동결제용 키(빌링키). 암호화해 저장한다 (CenterSubscription 의 encrypted 캐스트)
//   card_company, card_number: 카드사 이름과 토스페이먼츠가 일부를 가려서 준 카드 번호
//   billing_day: 결제 기준일(1 ~ 31, 첫 결제일의 날짜). 그 날이 없는 달은 말일에 결제한다
//   period_started_on, period_ended_on: 결제한 이용 기간. next_charge_on: 다음에 결제를 시도할 날 (실패하면 다음 날로 바뀐다)
//   retry_count: 첫 실패 뒤 다시 결제해 실패한 횟수. terms_agreed_at: 금액, 결제일, 실패 처리, 해지 기준에 동의한 시각
return new class extends Migration {
    public function up(): void
    {
        Schema::create('center_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->unique()->constrained('centers');
            $table->unsignedInteger('monthly_price')->nullable();
            $table->unsignedInteger('scheduled_monthly_price')->nullable();
            $table->date('scheduled_price_on')->nullable();
            $table->tinyInteger('is_exempt')->default(0);
            $table->string('status', 20)->default(SubscriptionStatus::PENDING);
            $table->string('customer_key', 50)->unique();
            $table->text('billing_key')->nullable();
            $table->string('card_company', 50)->nullable();
            $table->string('card_number', 50)->nullable();
            $table->unsignedTinyInteger('billing_day')->nullable();
            $table->date('period_started_on')->nullable();
            $table->date('period_ended_on')->nullable();
            $table->date('next_charge_on')->nullable();
            $table->unsignedTinyInteger('retry_count')->default(0);
            $table->dateTime('terms_agreed_at')->nullable();
            $table->dateTime('cancel_requested_at')->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->string('end_reason', 20)->nullable();
            $table->timestamps();

            // 매일 결제할 센터 찾기 (subscriptions:charge)
            $table->index(['status', 'next_charge_on']);
        });

        // 그때 있던 센터(지운 센터 포함)의 행도 만든다. 오픈 전이라 개발서버 시드 센터와 운영의 앱 심사용 센터뿐이어서 막히지 않게 결제 없이 이용으로 넣는다
        DB::table('centers')->orderBy('id')->pluck('id')->chunk(500)->each(fn ($centerIds) => DB::table('center_subscriptions')->insert(
            $centerIds->map(fn ($centerId) => [
                'center_id' => $centerId,
                'is_exempt' => 1,
                'status' => SubscriptionStatus::PENDING,
                'customer_key' => (string) Str::uuid(),
                'created_at' => now(),
                'updated_at' => now(),
            ])->values()->all()
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('center_subscriptions');
    }
};
