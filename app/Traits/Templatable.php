<?php

namespace App\Traits;

Trait Templatable
{
    public function collection()
    {
        return collect(range(0, 0))->map(function() {
            return new \stdClass();
        });
    }
}