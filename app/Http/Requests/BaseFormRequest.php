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

    /*
     * UseMedia 컬렉션에 저장할 값 하나의 규칙 (02 센터 로고와 사진, 06 트레이너 대표 사진과 사진 칸).
     * 새로 올린 파일은 imageFileRules 로 검사한다. 남길 사진은 받은 {id, name, url} 을 그대로 돌려보낸다
     */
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

    /*
     * 새로 올린 이미지 파일 하나의 규칙. $requirement 는 첫 규칙이다 (nullable, required, needWhen 결과).
     * 에디터 이미지 업로드와 같은 이미지 형식과 크기(10MB)만 받는다 (SVG 는 스크립트를 담을 수 있어 받지 않는다).
     * 이미지 편집 결과, 카메라 사진(Blob)은 파일 이름에 확장자가 없어 이름 검사(extensions)는 빼고 내용(mimes)만 본다. 저장할 때 내용으로 구한 확장자를 붙인다 (UseMedia)
     */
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

    /*
     * 파일 이름의 마지막 확장자나 내용으로 구한 확장자가 막는 확장자이면 실패하는 규칙.
     * Spatie 가 저장을 막는 확장자(php, pl, cgi, asp, htaccess 등)는 늘 넣는다. 저장에서 예외(500)가 나지 않게 검증에서 막는다.
     * 이름 가운데 조각(report.pl.pdf)은 저장 이름을 무작위로 지어(UseMedia) 저장되므로 보지 않는다
     */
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
        // user_id 는 users(회원)를 가리킨다. 트레이너, 대표 경로에서는 auth() 가 트레이너, 대표라 그 id 를 user_id 로 채우지 않는다 (트레이너가 만든 행은 trainer_id)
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