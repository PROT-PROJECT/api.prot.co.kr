<?php

namespace App\Http\Middleware;

use App\Enums\Locale;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;

/*
 * 요청 언어를 앱 로케일로 반영한다. 검증 메시지와 API 실패 메시지가
 * 전부 App::getLocale() 하나를 보게 하려는 목적이다.
 * 모델이나 리소스에서 요청 헤더를 직접 읽지 말 것: 큐, 배치 커맨드, 메일 발송처럼
 * 요청이 없는 경로에서는 헤더가 없어 항상 기본 언어로 나가버린다
 */
class LanguageMiddleware
{
    public function handle(Request $request, Closure $next)
    {
        // 헤더가 없어도 매번 명시적으로 설정한다. 조건부로 설정하면 프로세스를 재사용하는 환경(Octane, 테스트)에서
        // 앞 요청의 언어가 그대로 남아 다음 요청이 엉뚱한 언어로 응답한다
        App::setLocale($this->resolveLocale($request));

        return $next($request);
    }

    /*
     * locale 쿼리 → Accept-Language 헤더 순서로 보고, 지원하는 값이 없으면 기준 언어(Locale::getDefault()).
     * 쿼리를 먼저 보는 이유: 파일 다운로드, 결제 콜백처럼 브라우저가 직접 여는 GET 은
     * axios 를 거치지 않아 헤더가 없고, 프론트가 locale 을 쿼리로 실어 보낸다.
     * 브라우저가 보내는 "ja-JP,ja;q=0.9" 같은 형태는 받지 않는다. 프론트가 현재 로케일을 단일 값으로 실어 보낸다
     */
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
