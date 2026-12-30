<?php

namespace App\Http\Requests;

use App\Models\Image;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Spatie\MediaLibrary\MediaCollections\FileAdder;

class BaseFormRequest extends FormRequest
{
    protected bool $isAdmin;


    protected function needWhen(string $key, \Closure|string $value)
    {
        if (is_string($value)) {
            return $this->resolve($value === $this->{$key});
        }
        return $this->resolve($value($this->{$key}));
    }
    protected function resolve(bool $condition)
    {
        return $condition ? 'required' : 'nullable';
    }

    protected function mediaRules(mixed $value): array
    {
        if ($value instanceof UploadedFile) {
            return static::imageFileRules('nullable', $value);
        }

        // 남길 사진은 {id, name, url} 로만 받는다. 새 파일은 사진 칸에 그대로 보낸다
        return ['nullable', 'array', function (string $attribute, mixed $value, Closure $fail) {
            if (collect(Arr::dot((array) $value))->contains(fn (mixed $item) => $item instanceof UploadedFile)) {
                $fail('올릴 수 없는 파일 형식입니다.');
            }
        }];
    }

    protected static function imageFileRules(string $requirement, mixed $value): array
    {
        $extensions = Arr::join(Image::UPLOAD_EXTENSIONS, ',');
        $hasExtension = $value instanceof UploadedFile && $value->getClientOriginalExtension() !== '';

        return [
            $requirement,
            'file',
            "mimes:{$extensions}",
            ...($hasExtension ? ["extensions:{$extensions}"] : []),
            'max:' . Image::MAX_UPLOAD_KILOBYTES,
            static::blockedExtensionRule([], '올릴 수 없는 파일 형식입니다.'),
        ];
    }

    protected static function blockedExtensionRule(array $extensions, string $message): Closure
    {
        $blockedExtensions = collect(config('media-library.disallowed_extensions') ?? FileAdder::$defaultDisallowedExtensions)
            ->merge($extensions)
            ->map(fn (string $extension) => ltrim(strtolower($extension), '.'))
            ->all();

        return function (string $attribute, mixed $value, Closure $fail) use ($blockedExtensions, $message) {
            if (!$value instanceof UploadedFile) {
                return;
            }

            $fileExtensions = [strtolower($value->getClientOriginalExtension()), strtolower((string) $value->extension())];

            if (array_intersect($fileExtensions, $blockedExtensions) !== []) {
                $fail($message);
            }
        };
    }

    protected function getModel()
    {
        $controllerClass = $this->route()->getControllerClass();

        $controllerName = class_basename($controllerClass);

        $model = str_replace('Controller', '', $controllerName);

        return 'App\Models\\' . $model;
    }

    public function validated($key = null, $default = null)
    {
        $data = parent::validated($key, $default);
        $method = $this->getMethod();
        if ($this->isAdmin || $method === 'PATCH' || $method === 'PUT') {
            return $data;
        }
        $userId = auth()->user() instanceof User ? auth()->id() : null;

        if ($userId && !isset($data['user_id'])) {
            $data['user_id'] = $userId;
            $data['guest_id'] = null;
        } else {
            $data['guest_id'] = is_string($this->guest_id) ? $this->guest_id : null;
        }
        return $data;
    }

    protected function rules()
    {
        $method = $this->route()->getActionMethod();
        $this->isAdmin = str_contains($this->route()->getPrefix(), 'admin');
        return method_exists($this, $method) ? $this->container->call([$this, $method]) : [];
    }
}