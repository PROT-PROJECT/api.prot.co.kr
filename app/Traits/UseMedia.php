<?php

namespace App\Traits;

use App\Utils\ArrayUtils;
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

    public function initializeUseMedia(): void
    {
        $this->with = array_values(array_unique([...$this->with, 'media']));
    }

    public function addOptimizedMediaCollection(string $name, int $width = 600): MediaCollection
    {
        $mediaCollection = $this->addMediaCollection($name);

        $mediaCollection->registerMediaConversions(function (?Media $media = null) use ($width) {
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

    public function syncMedia($files = null): void
    {
        $current = $this->getMedia($this->collection);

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
                $keepIds[] = (int) $file['id'];
            }
        }

        $current->reject(fn($media) => in_array((int) $media->id, $keepIds, true))
                ->each(fn($media) => $media->delete());

        $this->unsetRelation('media');
    }

    public function addMediaFile(UploadedFile|string $file, ?string $collection = null, string $diskName = ''): Media
    {
        $isUploaded = $file instanceof UploadedFile;
        $originalName = $isUploaded ? $file->getClientOriginalName() : basename($file);
        $nameExtension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $extension = $nameExtension !== '' || !$isUploaded ? $nameExtension : strtolower((string) $file->extension());
        $displayName = $nameExtension === '' && $extension !== '' ? "{$originalName}.{$extension}" : $originalName;

        return $this->addMedia($file)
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
            'name' => $media->name,
            'url' => $media->hasGeneratedConversion(self::CONVERSION_OPTIMIZED)
                ? $media->getFullUrl(self::CONVERSION_OPTIMIZED)
                : $media->getFullUrl(),
        ];
    }
}
