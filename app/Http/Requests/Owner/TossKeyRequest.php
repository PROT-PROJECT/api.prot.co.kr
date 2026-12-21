<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\BaseFormRequest;
use App\Models\CenterTossKey;
use Closure;
use Illuminate\Support\Str;

class TossKeyRequest extends BaseFormRequest
{
    public function update()
    {
        return [
            'client_key' => ['bail', 'required', 'string', 'max:' . CenterTossKey::KEY_MAX_LENGTH, self::keyPrefixRule('클라이언트 키', CenterTossKey::CLIENT_KEY_PREFIX)],
            'secret_key' => ['bail', 'required', 'string', 'max:' . CenterTossKey::KEY_MAX_LENGTH, self::keyPrefixRule('시크릿 키', CenterTossKey::SECRET_KEY_PREFIX)],
        ];
    }

    private static function keyPrefixRule(string $keyName, string $prefix): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($keyName, $prefix) {
            if (!Str::startsWith($value, $prefix)) {
                $fail("{$keyName}는 {$prefix} 로 시작하는 라이브 키를 입력해주세요. 토스페이먼츠 개발자센터 API 키 메뉴의 주문서형, 결제창형 연동 키입니다.");
            }
        };
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
