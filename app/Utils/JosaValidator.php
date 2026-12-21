<?php

namespace App\Utils;

use Illuminate\Validation\Validator;

class JosaValidator extends Validator
{
    public function makeReplacements($message, $attribute, $rule, $parameters)
    {
        return StringUtils::resolveJosa(parent::makeReplacements($message, $attribute, $rule, $parameters));
    }
}
