<?php

namespace App\Enums;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

abstract class Enum
{
    public static function getValues(): array
    {
        $reflection = new \ReflectionClass(static::class);
        return array_values($reflection->getConstants());
    }

    public static function getKeys(): array
    {
        $reflection = new \ReflectionClass(static::class);
        return array_keys($reflection->getConstants());
    }

    public static function getEntries(): array
    {
        $reflection = new \ReflectionClass(static::class);
        return $reflection->getConstants();
    }

    public static function getOptions(): array
    {
        return array_map(function ($value) {
            return [
                'value' => $value,
                'label' => static::getLabel($value)
            ];
        }, static::getValues());
    }

    public static function ruleIn(): In
    {
        return Rule::in(static::getValues());
    }

    public static function enumerate(): string
    {
        $entries = static::getEntries();
        return implode(' | ', array_map(function ($key) use ($entries) {
            $value = $entries[$key];
            $label = static::getLabel($value);
            return "$key - $value ($label)";
        }, array_keys($entries)));
    }

    public abstract static function getLabel($value);
}