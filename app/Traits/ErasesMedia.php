<?php

namespace App\Traits;

use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

// 개인정보 삭제 (ErasesPersonalInfo, Owner) 가 같이 쓰는 파일 삭제
trait ErasesMedia
{
    // 저장소에서 지우지 못해 남은 파일의 미디어 id (eraseMedia)
    protected array $remainingMediaIds = [];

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
}
