<?php

namespace App\Http\Middleware;

use App\Enums\Locale;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;

class LanguageMiddleware
{
    public function handle(Request $request, Closure $next)
    {
        App::setLocale($this->resolveLocale($request));

        return $next($request);
    }

    protected function resolveLocale(Request $request): string
    {
        foreach ([$request->query('locale'), $request->header('Accept-Language')] as $locale) {
            if (in_array($locale, Locale::getValues(), true)) {
                return $locale;
            }
        }

        return Locale::getDefault();
    }
}
