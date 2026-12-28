<?php

namespace App\Traits;

use App\Utils\ArrayUtils;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Spatie\Image\Enums\Constraint;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\MediaCollection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

trait UseMedia
{
    use InteractsWithMedia;

    public const CONVERSION_OPTIMIZED = 'optimized';

    // 미디어 N+1 방지 — UseMedia 사용 모델은 media 관계를 항상 eager-load.
    //  $with 속성 대신 트레이트 initialize 훅으로 추가 → 특정 모델은 이 메서드를 override 해 opt-out 가능(예: User).
    //  컨트롤러에서 ->with('campaign'/'user'/'brand') 시 중첩 media 도 자동 로드됨.
    public function initializeUseMedia(): void
    {
        $this->with = array_values(array_unique([...$this->with, 'media']));
    }

    // 잠금 조회에는 media 를 붙이지 않는다. 잠금 사이에 일반 조회가 끼면 MySQL(REPEATABLE READ)이 그때의 상태를
    //  트랜잭션 끝까지 읽어, 잠금을 기다린 요청이 앞 요청이 바꾼 값을 못 보고 같은 일을 두 번 한다.
    public static function bootUseMedia(): void
    {
        static::addGlobalScope('lockWithoutMedia', function (Builder $builder) {
            if ($builder->getQuery()->lock !== null) {
                $builder->without('media');
            }
        });
    }

    // 화면에 노출되는 이미지 컬렉션 등록. 원본과 함께 경량본(WebP)을 만들고, useMedia 는 경량본 주소를 내려준다.
    //  원본을 그대로 내려주면 전송량이 커져 CDN 요금이 늘어난다.
    //  내려받는 용도의 첨부 컬렉션은 원본이 나가야 하므로 addMediaCollection 을 그대로 쓴다.
    public function addOptimizedMediaCollection(string $name, int $width = 600): MediaCollection
    {
        $mediaCollection = $this->addMediaCollection($name);

        $mediaCollection->registerMediaConversions(function (?Media $media = null) use ($width) {
            // 움직이는 GIF 는 WebP 로 바꾸면 첫 장면만 남으므로 원본을 그대로 쓴다
            if ($media?->mime_type === 'image/gif') {
                return;
            }

            $this->addMediaConversion(self::CONVERSION_OPTIMIZED)
                ->format('webp')
                ->width($width, [Constraint::PreserveAspectRatio, Constraint::DoNotUpsize])
                ->quality(80);
        });

        return $mediaCollection;
    }

    /*
     * 컬렉션을 보낸 목록에 맞춘다. 새 파일(UploadedFile)은 더하고, 남길 미디어는 응답의 {id, name, url} 을 그대로 보낸 것의 id 로 고르고, 나머지는 지운다.
     * 이름으로 고르면 이미지 편집 결과(Blob)처럼 이름이 같은 파일(blob.png)을 서로 구분하지 못한다.
     * 이 모델 컬렉션의 미디어 중에서만 고르므로 다른 모델의 id 를 보내도 붙지 않는다
     */
    public function syncMedia($files = null): void
    {
        $current = $this->getMedia($this->collection);

        // 단일 값(남길 id / UploadedFile / 연관배열 descriptor)을 리스트로 정규화 (null → 컬렉션 비우기)
        $files = match (true) {
            $files === null => [],
            is_scalar($files) => [['id' => $files]],
            ArrayUtils::isArray($files) => $files,
            default => [$files],
        };

        $keepIds = [];
        foreach ($files as $file) {
            if ($file instanceof UploadedFile) {
                $this->addMediaFile($file);
            } elseif (isset($file['id'])) {
                // FormData 로 오면 id 가 글자다
                $keepIds[] = (int) $file['id'];
            }
        }

        // 유지 목록에 없는 기존 미디어 삭제
        $current->reject(fn($media) => in_array((int) $media->id, $keepIds, true))
                ->each(fn($media) => $media->delete());

        // addMedia/delete 는 로드된 media 관계 캐시를 갱신하지 않으므로 무효화 —
        // 같은 인스턴스로 Resource 직렬화 시 stale 목록이 나가는 것을 방지
        // (spatie 의 updateMedia/clearMediaCollection 도 동일하게 unset($this->media) 수행)
        $this->unsetRelation('media');
    }

    /*
     * 파일 하나를 컬렉션에 더한다 (올린 파일, 시더의 public 파일 경로). $collection 을 주지 않으면 고른 컬렉션(img() 등)이고, $diskName 을 주지 않으면 기본 미디어 디스크다.
     * 저장 이름(file_name)은 추측할 수 없는 무작위 글자에 확장자를 붙여 짓고, 화면에 보이는 이름(name)은 올린 파일 이름을 그대로 둔다.
     *   미디어 디스크가 공개이고 주소가 {media id}/{저장 이름} 이라 저장 이름을 알 수 있으면(카메라, 이미지 편집 Blob 의 blob.png) id 를 늘려 가며 남의 파일을 받을 수 있다
     *   Spatie 는 저장 이름의 첫 점 뒤 모든 조각을 막는 확장자(pl, cgi 등)와 견줘 예외를 던져서, 마지막 확장자 검사를 통과한 IMG.cgi.jpg 도 500 이 난다
     * 확장자는 이름의 마지막 확장자다. 이름에 없으면(Blob) 내용으로 구해 보이는 이름에도 붙인다.
     * 확장자가 없으면 윈도우에서 경량본 변환용 임시 파일을 만들지 못한다 (파일 종류를 알 수 없으면 확장자 없이 둔다)
     */
    public function addMediaFile(UploadedFile|string $file, ?string $collection = null, string $diskName = ''): Media
    {
        $isUploaded = $file instanceof UploadedFile;
        $originalName = $isUploaded ? $file->getClientOriginalName() : basename($file);
        $nameExtension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $extension = $nameExtension !== '' || !$isUploaded ? $nameExtension : strtolower((string) $file->extension());
        $displayName = $nameExtension === '' && $extension !== '' ? "{$originalName}.{$extension}" : $originalName;

        return $this->addMedia($file)
            // 시더는 public 파일을 옮기지 않고 복사한다
            ->preservingOriginal(!$isUploaded)
            ->usingName(Str::substr($displayName, 0, 255))
            ->usingFileName(Str::random(40) . ($extension === '' ? '' : ".{$extension}"))
            ->toMediaCollection($collection ?? $this->collection, $diskName);
    }

    public function useMedia(): ?array
    {
        $isSingleFile = $this->getMediaCollection($this->collection)?->singleFile ?? false;
        $medias = $this->getMedia($this->collection);

        if ($isSingleFile) {
            $media = $medias->first();
            return $media ? $this->formatMedia($media) : null;
        }

        return $medias->map(fn($media) => $this->formatMedia($media))->values()->all();
    }

    protected function formatMedia($media): array
    {
        return [
            'id' => $media->id,
            // 올린 파일 이름 (저장 이름은 무작위다, addMediaFile)
            'name' => $media->name,
            // 경량본이 아직 없으면(큐 대기 중이거나 변환 대상이 아니면) 원본 주소를 내려준다
            'url' => $media->hasGeneratedConversion(self::CONVERSION_OPTIMIZED)
                ? $media->getFullUrl(self::CONVERSION_OPTIMIZED)
                : $media->getFullUrl(),
        ];
    }
}
