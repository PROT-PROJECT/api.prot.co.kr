<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\BaseFormRequest;
use App\Models\CenterTossKey;
use Closure;
use Illuminate\Support\Str;

// 대표 지금 센터의 토스페이먼츠 키 등록 (설정 토스페이먼츠 결제 카드, 사용자 결정 12-11)
class TossKeyRequest extends BaseFormRequest
{
    /*
     * 토스페이먼츠 개발자센터 API 키 메뉴의 주문서형, 결제창형 연동 라이브 키(live_gck_, live_gsk_)만 받는다. 운영서버의 회원앱 결제창(결제위젯)이 이 키로 뜬다.
     * 로컬과 개발서버도 같다. 그 서버는 등록한 키를 쓰지 않고 .env 의 토스 테스트 키로 결제해서 테스트 키를 받지 않는다 (사용자 지시 12-11, CenterTossKey::CLIENT_KEY_PREFIX)
     */
    public function update()
    {
        return [
            'client_key' => ['bail', 'required', 'string', 'max:' . CenterTossKey::KEY_MAX_LENGTH, self::keyPrefixRule('클라이언트 키', CenterTossKey::CLIENT_KEY_PREFIX)],
            'secret_key' => ['bail', 'required', 'string', 'max:' . CenterTossKey::KEY_MAX_LENGTH, self::keyPrefixRule('시크릿 키', CenterTossKey::SECRET_KEY_PREFIX)],
        ];
    }

    // 키가 라이브 키이고 연동 키 종류(gck, gsk)가 맞는지. 테스트 키나 API 개별 연동 키(ck, sk)를 넣으면 어느 키를 넣어야 하는지 알려준다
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
