<?php

namespace App\Models;

use Illuminate\Support\Facades\DB;
use App\Services\MemberGrowth;
use App\Traits\ErasesPersonalInfo;
use App\Traits\HasCurrentCenter;
use App\Traits\JoinsByContact;
use App\Traits\ReceivesNotifications;
use App\Traits\RecordsConsents;
use App\Traits\SuspendsAccount;
use App\Traits\UseMedia;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\MediaLibrary\HasMedia;
use Tymon\JWTAuth\Contracts\JWTSubject;

class User extends Authenticatable implements HasMedia, JWTSubject
{
    use HasApiTokens, HasFactory, UseMedia, SoftDeletes, JoinsByContact, ReceivesNotifications, HasCurrentCenter, ErasesPersonalInfo, SuspendsAccount, RecordsConsents;

    protected $guarded = ["id"];

    protected $collection = 'img';

    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    public function getJWTCustomClaims()
    {
        return [];
    }

    protected $casts = [
    ];

    public function registerMediaCollections(): void
    {
        $this->addOptimizedMediaCollection('img')->singleFile();
    }

    public function img()
    {
        $this->collection = 'img';
        return $this;
    }

    public function getRestorableUntil(): string
    {
        return Carbon::parse($this->deleted_at)->addDays(self::REJOIN_BLOCKED_DAYS)->toDateTimeString();
    }

    public function withdraw(?string $reason): void
    {
        $this->update(['withdraw_reason' => $reason]);
        $this->delete();
    }

    protected function eraseOwnRecords(): void
    {
        $this->update(['nickname' => null, 'nickname_changed_at' => null]);

        // 카카오, Apple 연결을 지운다. 정지했거나 신고를 확인 중인 계정은 연락처처럼 남겨 다시 가입하지 못하게 한다
        if (!$this->isSuspended() && !$this->hasPendingReport()) {
            DB::table('user_social_accounts')->where('user_id', $this->id)->delete();
        }

        PtHealthRecord::query()->where('user_id', $this->id)->get()->each->deleteAndWithdraw();

        $centerUserIds = $this->centerUsers()->withTrashed()->pluck('id');

        Inquiry::query()->whereIn('center_user_id', $centerUserIds)->eachById(function (Inquiry $inquiry) {
            if ($this->eraseMedia($inquiry)) {
                $inquiry->delete();
            }
        });
        Review::query()->whereIn('center_user_id', $centerUserIds)->delete();
        Lesson::query()->whereIn('center_user_id', $centerUserIds)->whereNotNull('satisfaction_opinion')->update(['satisfaction_opinion' => null]);

        $workouts = Workout::query()->whereIn('center_user_id', $centerUserIds);
        WorkoutSet::query()->whereIn('workout_id', $workouts->clone()->select('id'))->delete();
        $workouts->delete();

        foreach ([PtBooking::class, PtBookingOrder::class, Consultation::class] as $requestClass) {
            $requestClass::query()->whereIn('center_user_id', $centerUserIds)->whereNotNull('description')->update(['description' => null]);
        }

        $this->blocks()->delete();
        TrainerBlock::query()->where('user_id', $this->id)->delete();
    }

    public function centerUsers()
    {
        return $this->hasMany(CenterUser::class);
    }

    public function refreshGrowth(): void
    {
        $this->forceFill([
            'xp' => (int) $this->xpHistories()->sum('xp'),
            'attendance_count' => MemberGrowth::of($this)->attendanceCount,
        ])->saveQuietly();
    }

    public function xpHistories()
    {
        return $this->hasMany(XpHistory::class);
    }

    public function canUseCenter(Center $center): bool
    {
        return $center->isUsable() && ($center->id === $this->center_id || $this->centerUsers()->where('center_id', $center->id)->exists());
    }

    public function blocks()
    {
        return $this->hasMany(Block::class);
    }
}
