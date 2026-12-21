<?php

use App\Enums\ConsentDocument;
use App\Models\Trainer;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const REQUIRED_CONSENT_SINCE = '2026-12-15 13:42:00';

    public function up(): void
    {
        Schema::create('consent_records', function (Blueprint $table) {
            $table->id();
            $table->morphs('account');
            $table->string('document');
            $table->string('version')->nullable();
            $table->foreignId('center_id')->nullable()->constrained();
            $table->string('platform')->nullable();
            $table->dateTime('agreed_at');
            $table->dateTime('withdrawn_at')->nullable();
            $table->timestamps();
        });

        $this->fillAgreedConsents();
    }

    public function down(): void
    {
        Schema::dropIfExists('consent_records');
    }

    public function fillAgreedConsents(): void
    {
        $userType = (new User())->getMorphClass();
        $trainerType = (new Trainer())->getMorphClass();

        $this->insertAgreedAt(DB::table('users'), $userType, ConsentDocument::USER_TERMS, 'terms_agreed_at');
        $this->insertAgreedAt(DB::table('users'), $userType, ConsentDocument::MARKETING, 'marketing_agreed_at');
        $this->insertAgreedAt(DB::table('users'), $userType, ConsentDocument::LOCATION_TERMS, 'location_agreed_at');
        $this->insertAgreedAt(DB::table('trainers'), $trainerType, ConsentDocument::TRAINER_TERMS, 'terms_agreed_at');
        $this->insertAgreedAt(DB::table('trainers')->where('terms_agreed_at', '>=', self::REQUIRED_CONSENT_SINCE), $trainerType, ConsentDocument::TRAINER_PROFILE, 'terms_agreed_at');
        $this->insertAgreedAt(DB::table('trainers'), $trainerType, ConsentDocument::MARKETING, 'marketing_agreed_at');
        $this->insertAgreedAt(DB::table('trainers'), $trainerType, ConsentDocument::LOCATION_TERMS, 'location_agreed_at');

        $now = now()->format('Y-m-d H:i:s');
        DB::table('consent_records')->insertUsing(
            ['account_type', 'account_id', 'document', 'center_id', 'agreed_at', 'created_at', 'updated_at'],
            DB::table('center_users')
                ->selectRaw('?, user_id, ?, center_id, linked_at, ?, ?', [$userType, ConsentDocument::CENTER_THIRD_PARTY, $now, $now])
                ->whereNotNull('user_id')
                ->where('linked_at', '>=', self::REQUIRED_CONSENT_SINCE)
                ->orderBy('linked_at')
                ->orderBy('id'),
        );
    }

    private function insertAgreedAt(Builder $accountQuery, string $accountType, string $document, string $agreedAtColumn): void
    {
        $now = now()->format('Y-m-d H:i:s');

        DB::table('consent_records')->insertUsing(
            ['account_type', 'account_id', 'document', 'agreed_at', 'created_at', 'updated_at'],
            $accountQuery
                ->selectRaw("?, id, ?, {$agreedAtColumn}, ?, ?", [$accountType, $document, $now, $now])
                ->whereNotNull($agreedAtColumn)
                ->orderBy($agreedAtColumn)
                ->orderBy('id'),
        );
    }
};
