<?php

namespace App\Traits;

use App\Enums\MessageType;
use App\Models\ClientError;
use App\Models\ContactVerification;
use App\Models\Message;
use App\Services\ErasureLedger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/*
 * 탈퇴한 계정 (회원 User, 트레이너 Trainer)의 개인정보 삭제 (사용자 지시 12-14, 정해야할것 16-7).
 * 탈퇴는 soft delete 만 하고(계정 복구, 재가입 막기에 휴대폰 번호가 필요하다), 복구 기간 7일이 지나면 accounts:erase-withdrawn 이 여기를 부른다.
 * 계정 행은 다른 기록이 가리켜서 이름, 연락처를 지운 채 남기고, 본인이 쓴 글과 올린 파일은 지운다.
 * 센터 명부(center_users)와 회원권, 이용권, 예약, 수업, 루틴, 출석, 결제는 센터의 기록이라 남긴다 (앱 개인정보처리방침의 보관 기준).
 * 이용이 정지된 계정은 같은 번호로 다시 가입하지 못하게 연락처만 남기고, 정지를 해제할 때 지운다 (SuspendsAccount::changeSuspension).
 * 상대가 신고한 대화를 관리자가 처리하기 전이면 확인하고 정지할 수 있게 메시지와 연락처를 남기고, 처리한 뒤에 지운다.
 * JoinsByContact(복구 기간), ReceivesNotifications(알림 관계), UseMedia(사진), SuspendsAccount(정지)와 같이 쓴다
 */
trait ErasesPersonalInfo
{
    // 개인정보를 지운 계정의 이름. 이름 칸은 비울 수 없고 지난 대화, 수업, 결제 화면에 이 이름이 보인다
    public const ERASED_NAME = '알 수 없음';

    // 저장소에서 지우지 못해 남은 파일의 미디어 id (eraseMedia)
    protected array $remainingMediaIds = [];

    // 계정 종류마다 따로 지우는 값 (회원의 문의, 운동 기록, 트레이너의 프로필 등)
    abstract protected function eraseOwnRecords(): void;

    // 개인정보를 지울 탈퇴 계정. 복구 기간이 지났고 아직 다 지우지 않았다 (복구 기간 안인 계정은 scopeRecentlyWithdrawn)
    public function scopeWherePersonalInfoErasable(Builder $query): void
    {
        $query->onlyTrashed()
            ->where($query->qualifyColumn('deleted_at'), '<=', now()->subDays(self::REJOIN_BLOCKED_DAYS))
            ->whereNull($query->qualifyColumn('personal_info_erased_at'));
    }

    /*
     * 개인정보를 지운다. 저장소의 파일 삭제는 되돌릴 수 없어 트랜잭션으로 묶지 않고, 몇 번을 불러도 같은 결과가 되게 한다.
     * 중간에 오류가 나거나 신고를 처리하지 않은 대화의 메시지가 남으면 personal_info_erased_at 이 비어 있어 다음 날 다시 지운다
     */
    public function erasePersonalInfo(): void
    {
        // 백업을 복원하면 지운 값이 되살아나서, 지운 계정의 종류와 번호만 DB 밖에 남긴다 (accounts:reapply-erasures)
        ErasureLedger::record($this);

        // 연락처를 지우기 전에 그 번호의 인증 기록부터 지운다. 같은 번호로 새로 가입하는 중인 인증은 남긴다
        ContactVerification::query()
            ->where('contact', $this->contact)
            ->where('account_type', $this->getMorphClass())
            ->where('updated_at', '<', now()->subMinutes(ContactVerification::VERIFIED_TTL_MINUTES))
            ->delete();

        $this->update(['name' => self::ERASED_NAME, 'contact' => $this->isSuspended() || $this->hasPendingReport() ? $this->contact : null]);
        $this->eraseMedia($this);

        $this->notifications()->delete();
        $this->notificationSettings()->delete();
        $this->pushTokens()->delete();
        ClientError::query()->whereMorphedTo('account', $this)->delete();

        $this->eraseOwnRecords();

        // 신고를 처리하기 전인 대화의 메시지는 관리자가 확인할 수 있게 두고 처리한 뒤에 지운다
        $this->writtenMessages()
            ->whereDoesntHave('conversation.reports', fn (Builder $reportQuery) => $reportQuery->pending())
            ->eachById(function (Message $message) {
                if ($this->eraseMedia($message)) {
                    $message->delete();
                }
            });

        // 파일을 지우지 못해도 나머지 개인정보는 위에서 다 지우고, 끝에서 한 번에 알린다
        throw_if($this->remainingMediaIds, RuntimeException::class, '저장소에서 지우지 못한 파일이 있습니다. media id: ' . implode(', ', $this->remainingMediaIds));

        if (!$this->writtenMessages()->exists()) {
            $this->markErased();
        }
    }

    // 지움을 표시하면서 탈퇴 사유는 익명 통계(월, 계정 종류, 사유)로만 남기고 계정에서는 지운다. 두 번 불려도 한 번만 센다
    private function markErased(): void
    {
        DB::transaction(function () {
            $account = static::withTrashed()->lockForUpdate()->findOrFail($this->getKey());

            if ($account->personal_info_erased_at !== null) {
                return;
            }

            $key = ['month' => Carbon::parse($account->deleted_at)->format('Y-m'), 'account_type' => $this->getMorphClass(), 'reason' => $account->withdraw_reason ?? ''];
            DB::table('withdraw_stats')->insertOrIgnore($key);
            DB::table('withdraw_stats')->where($key)->increment('count');

            // 지우는 사이에 정지가 풀렸으면 남겨 두었던 연락처와 소셜 연결도 지운다 (releaseSuspension 은 지움 표시 전이라 두고 간다)
            $keptInfo = $account->isSuspended() ? [] : ['contact' => null];
            if ($keptInfo) {
                $this->deleteSocialAccounts();
            }

            $this->update([...$keptInfo, 'withdraw_reason' => null, 'personal_info_erased_at' => now()->format('Y-m-d H:i:s')]);
        });
    }

    // 개인정보를 지운 계정인지. 메시지가 남으면 personal_info_erased_at 이 비어 있고 정지된 계정은 연락처가 남아서 이름으로 본다. 복구 기간 안의 계정은 지우기 전이라 이름이 같아도 아니다
    public function isPersonalInfoErased(): bool
    {
        return $this->trashed()
            && Carbon::parse($this->deleted_at)->lte(now()->subDays(self::REJOIN_BLOCKED_DAYS))
            && $this->name === self::ERASED_NAME;
    }

    // 이 계정이 메시지를 보낸 대화에 상대가 신고하고 관리자가 처리하지 않은 신고가 있는지. 내가 신고한 행은 내 계정 칸(user_id, trainer_id)이 차 있다
    private function hasPendingReport(): bool
    {
        return $this->writtenMessages()
            ->whereHas('conversation.reports', fn (Builder $reportQuery) => $reportQuery->pending()->whereNull($this->getForeignKey()))
            ->exists();
    }

    /*
     * 모델에 올린 파일을 저장소에서 지우고 미디어 행을 지운다. 다 지웠으면 true 다. 지우지 못한 파일은 행을 남겨 다음 날 다시 지운다.
     * 미디어 라이브러리는 행을 먼저 지우고 파일 삭제 실패를 알리지 않는다. 폴더 목록부터 조회해서, 목록 권한이 없는 S3 키로는 파일이 공개 주소에 그대로 남는다.
     * 그래서 원본과 경량본의 경로를 직접 지우고, 행은 이벤트 없이 지워 미디어 라이브러리가 다시 지우지 않게 한다
     */
    protected function eraseMedia(HasMedia $model): bool
    {
        $model->media()->get()->each(function (Media $media) {
            $conversionPaths = collect($media->getMediaConversionNames())->map(fn (string $conversionName) => $media->getPathRelativeToRoot($conversionName))->all();
            $isDeleted = Storage::disk($media->disk)->delete($media->getPathRelativeToRoot())
                && Storage::disk($media->conversions_disk ?? $media->disk)->delete($conversionPaths);

            if (!$isDeleted) {
                $this->remainingMediaIds[] = $media->id;
                return;
            }

            $media->deleteQuietly();
        });

        return $model->media()->doesntExist();
    }

    // 직접 쓴 메시지 (글, 사진, 파일). 수업 안내 카드는 서버가 트레이너 이름으로 만든 것이라 회원이 수업일지를 계속 열 수 있게 뺀다
    private function writtenMessages()
    {
        return $this->morphMany(Message::class, 'sender')->whereNotIn('type', MessageType::getLessonNoticeTypes());
    }
}
