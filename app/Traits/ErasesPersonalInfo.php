<?php

namespace App\Traits;

use App\Enums\MessageType;
use App\Models\ClientError;
use App\Models\ContactVerification;
use App\Models\Message;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

trait ErasesPersonalInfo
{
    public const ERASED_NAME = '알 수 없음';

    protected array $remainingMediaIds = [];

    abstract protected function eraseOwnRecords(): void;

    public function scopeWherePersonalInfoErasable(Builder $query): void
    {
        $query->onlyTrashed()
            ->where($query->qualifyColumn('deleted_at'), '<=', now()->subDays(self::REJOIN_BLOCKED_DAYS))
            ->whereNull($query->qualifyColumn('personal_info_erased_at'));
    }

    public function erasePersonalInfo(): void
    {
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

        $this->writtenMessages()
            ->whereDoesntHave('conversation.reports', fn (Builder $reportQuery) => $reportQuery->pending())
            ->eachById(function (Message $message) {
                if ($this->eraseMedia($message)) {
                    $message->delete();
                }
            });

        throw_if($this->remainingMediaIds, RuntimeException::class, '저장소에서 지우지 못한 파일이 있습니다. media id: ' . implode(', ', $this->remainingMediaIds));

        if (!$this->writtenMessages()->exists()) {
            $this->update(['personal_info_erased_at' => now()->format('Y-m-d H:i:s')]);
        }
    }

    public function isPersonalInfoErased(): bool
    {
        return $this->trashed()
            && Carbon::parse($this->deleted_at)->lte(now()->subDays(self::REJOIN_BLOCKED_DAYS))
            && $this->name === self::ERASED_NAME;
    }

    private function hasPendingReport(): bool
    {
        return $this->writtenMessages()
            ->whereHas('conversation.reports', fn (Builder $reportQuery) => $reportQuery->pending()->whereNull($this->getForeignKey()))
            ->exists();
    }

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

    private function writtenMessages()
    {
        return $this->morphMany(Message::class, 'sender')->whereNotIn('type', MessageType::getLessonNoticeTypes());
    }
}
