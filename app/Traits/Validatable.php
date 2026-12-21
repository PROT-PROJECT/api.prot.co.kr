<?php

namespace App\Traits;

use Illuminate\Validation\ValidationException;

trait Validatable
{
    public function validateModelField($value, $fieldName)
    {
        if ($value === null) {
            throw ValidationException::withMessages([
                'import' => "{$this->currentRow}행의 {$fieldName}이 부적절합니다."
            ]);
        }
    }

    private function isValid(mixed $value)
    {
        if (is_numeric($value)) {
            return true;
        }
        return !empty($value);
    }

    public function validateBooleanField($value, $fieldName, $truthy, $falsy){
        if (!in_array($value, [$truthy, $falsy])) {
            throw ValidationException::withMessages([
                'import' => "{$this->currentRow}행의 {$fieldName}값은 {$truthy} 또는 {$falsy}여야 합니다."
            ]);
        }
    }

    public function validateTextField($value, $fieldName)
    {
        if (!$this->isValid($value)) {
            throw ValidationException::withMessages([
                'import' => "{$this->currentRow}행의 {$fieldName}이 비어있습니다."
            ]);
        }
    }

    public function validateEnumField($value, $fieldName, $enumClass)
    {
        if (!$this->isValid($value)) {
            throw ValidationException::withMessages([
                'import' => "{$this->currentRow}행의 {$fieldName}이 부적절합니다. 유효값: {$enumClass::enumerate()}"
            ]);
        }
    }
}