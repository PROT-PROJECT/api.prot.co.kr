<?php

namespace App\Traits;

trait ValidatesLocation
{
    public static function locationRules(): array
    {
        return [
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
        ];
    }

    public function getLocation(): array
    {
        return [
            $this->filled('latitude') ? (float) $this->latitude : null,
            $this->filled('longitude') ? (float) $this->longitude : null,
        ];
    }
}
