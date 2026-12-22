<?php

namespace App\Utils;

use Illuminate\Validation\Validator;

/**
 * 검증 문구의 조사 표기('(은)는' 등)를 필드 이름의 받침에 맞는 조사로 바꿔 주는 검증기.
 * ko/validation.php 는 어떤 필드 이름이 들어올지 몰라 조사를 두 가지로 적어 두므로, 이름이 채워진 뒤에 하나를 고른다.
 * AppServiceProvider 에서 기본 검증기로 등록해 FormRequest 와 $request->validate() 가 모두 이 검증기를 쓴다.
 */
class JosaValidator extends Validator
{
    public function makeReplacements($message, $attribute, $rule, $parameters)
    {
        return StringUtils::resolveJosa(parent::makeReplacements($message, $attribute, $rule, $parameters));
    }
}
