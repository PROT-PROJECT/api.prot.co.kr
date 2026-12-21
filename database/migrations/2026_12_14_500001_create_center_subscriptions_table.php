<?php

use App\Enums\SubscriptionStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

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

            $table->index(['status', 'next_charge_on']);
        });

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
