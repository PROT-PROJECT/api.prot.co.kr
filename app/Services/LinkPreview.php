<?php

namespace App\Services;

use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
 * 외부 링크 미리보기 (수업일지 추가 PT 일지 링크 시트, Figma 수정본 1013:6127 주석).
 * 붙여 넣은 주소의 제목, 출처, 대표 이미지를 읽는다. YouTube 는 oEmbed 로 영상 제목, 채널 이름, 썸네일을 받고, 그 밖의 주소는 HTML 의 og 태그(없으면 title)를 읽는다
 * 읽지 못한 값은 null 로 돌려주고 화면은 Figma 주석대로 이미지가 없으면 이미지 자리를 접고, 제목이 없으면 도메인과 원래 주소를 보인다
 *   주소가 응답하지 않거나 HTML 이 아니거나 막힌 사이트는 흔한 일이라 오류로 돌려주지 않는다
 * 서버가 대신 주소를 여는 기능이라 내부망을 읽는 데 쓰이지 않게 한다 (SSRF)
 *   http, https 의 기본 포트만 열고, 호스트의 모든 IP 가 공개 주소일 때만 연다. 연결은 확인한 IP 로 고정하고(curl 의 CURLOPT_RESOLVE), 리다이렉트도 매번 같은 확인을 한다
 *   curl 옵션은 Guzzle 이 curl 로 보낼 때만 걸린다. stream 옵션을 주면 curl 옵션을 무시하는 StreamHandler 로 가서 쓰지 않는다
 *   HTML 이 최대 크기를 넘거나 전체 시간 제한을 넘으면 받기를 멈추고 빈 미리보기로 둔다
 * 같은 주소는 하루 동안 다시 읽지 않는다. 읽은 값이 없는 미리보기(사이트가 잠시 응답하지 않은 경우 등)는 10분만 둔다
 */
class LinkPreview
{
    const TIMEOUT_SECONDS = 5;

    const CONNECT_TIMEOUT_SECONDS = 3;

    // 받는 HTML 최대 크기. 넘으면 받기를 멈추고 빈 미리보기로 둔다
    const MAX_BODY_BYTES = 2 * 1024 * 1024;

    const MAX_REDIRECTS = 3;

    const CACHE_SECONDS = 86400;

    // 제목도 이미지도 읽지 못한 미리보기를 두는 시간
    const EMPTY_CACHE_SECONDS = 600;

    // 제목, 출처 최대 글자 수
    const MAX_TEXT_LENGTH = 200;

    const USER_AGENT = 'Mozilla/5.0 (compatible; PROT-LinkPreview/1.0)';

    const YOUTUBE_OEMBED_URL = 'https://www.youtube.com/oembed';

    const YOUTUBE_HOSTS = ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'music.youtube.com', 'youtu.be'];

    const DEFAULT_PORTS = ['http' => 80, 'https' => 443];

    public function __construct(private HostResolver $hostResolver)
    {
    }

    /*
     * 주소의 미리보기 {url, domain, title, site_name, image_url, is_youtube}.
     * domain 은 앞의 www. 를 뺀 호스트다 (Figma 출처 줄 '서울아산병원, youtube.com' 의 뒤쪽). site_name 은 YouTube 는 채널 이름, 그 밖은 og:site_name 이다
     */
    public function getPreview(string $url): array
    {
        $cacheKey = 'link-preview:' . sha1($url);
        $cachedPreview = Cache::get($cacheKey);

        if ($cachedPreview !== null) {
            return $cachedPreview;
        }

        $preview = $this->readPreview($url);
        $isEmpty = $preview['title'] === null && $preview['image_url'] === null;
        Cache::put($cacheKey, $preview, $isEmpty ? self::EMPTY_CACHE_SECONDS : self::CACHE_SECONDS);

        return $preview;
    }

    private function readPreview(string $url): array
    {
        $host = self::getHost($url);
        $isYoutube = in_array($host, self::YOUTUBE_HOSTS, true);
        $values = $isYoutube ? $this->readYoutube($url) : $this->readHtmlPage($url);

        return [
            'url' => $url,
            'domain' => Str::startsWith($host, 'www.') ? Str::after($host, 'www.') : $host,
            'title' => $values['title'] ?? null,
            'site_name' => $values['site_name'] ?? null,
            'image_url' => $values['image_url'] ?? null,
            'is_youtube' => $isYoutube ? 1 : 0,
        ];
    }

    // YouTube oEmbed 의 영상 제목, 채널 이름, 썸네일. 없는 영상, 비공개 영상은 빈 값이다
    private function readYoutube(string $url): array
    {
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)->acceptJson()->get(self::YOUTUBE_OEMBED_URL, ['url' => $url, 'format' => 'json']);
        } catch (ConnectionException|TransferException) {
            return [];
        }

        if (!$response->successful()) {
            return [];
        }

        return [
            'title' => self::toText($response->json('title')),
            'site_name' => self::toText($response->json('author_name')),
            'image_url' => self::toHttpUrl($response->json('thumbnail_url')),
        ];
    }

    // HTML 의 og:title(없으면 twitter:title, title), og:site_name, og:image(없으면 twitter:image). 읽지 못하면 빈 값이다
    private function readHtmlPage(string $url): array
    {
        $page = $this->fetchHtml($url);

        if ($page === null) {
            return [];
        }

        return self::parseHtml($page['html'], $page['url']);
    }

    // 리다이렉트를 따라가며 HTML 을 읽는다 {html, url: 마지막 주소}. 공개 주소가 아니거나 HTML 이 아니거나 응답이 없으면 null
    private function fetchHtml(string $url): ?array
    {
        $currentUrl = $url;

        for ($redirectCount = 0; $redirectCount <= self::MAX_REDIRECTS; $redirectCount++) {
            $resolvedIp = $this->getPublicIp($currentUrl);

            if ($resolvedIp === null) {
                return null;
            }

            $host = self::getHost($currentUrl);
            $port = self::DEFAULT_PORTS[strtolower((string) parse_url($currentUrl, PHP_URL_SCHEME))];
            $pinnedIp = Str::contains($resolvedIp, ':') ? "[{$resolvedIp}]" : $resolvedIp;

            try {
                $response = Http::timeout(self::TIMEOUT_SECONDS)
                    ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                    ->withoutRedirecting()
                    ->withHeaders(['User-Agent' => self::USER_AGENT, 'Accept' => 'text/html,application/xhtml+xml'])
                    ->withOptions(['curl' => [
                        CURLOPT_RESOLVE => ["{$host}:{$port}:{$pinnedIp}"],
                        // 받은 크기가 최대 크기를 넘으면 0 이 아닌 값을 돌려줘 curl 이 받기를 멈추게 한다 (TransferException)
                        CURLOPT_NOPROGRESS => false,
                        CURLOPT_PROGRESSFUNCTION => fn ($curlHandle, int $downloadTotal, int $downloaded) => $downloaded > self::MAX_BODY_BYTES ? 1 : 0,
                    ]])
                    ->get($currentUrl);
            } catch (ConnectionException|TransferException) {
                return null;
            }

            if ($response->redirect()) {
                $location = $response->header('Location');

                if ($location === '') {
                    return null;
                }

                $currentUrl = self::toAbsoluteUrl($location, $currentUrl);

                if ($currentUrl === null) {
                    return null;
                }

                continue;
            }

            $contentType = strtolower($response->header('Content-Type'));

            if (!$response->successful() || !Str::contains($contentType, 'html')) {
                return null;
            }

            return ['html' => self::toUtf8($response->body(), $contentType), 'url' => $currentUrl];
        }

        return null;
    }

    /*
     * 주소를 열어도 되는 IP. http, https 의 기본 포트이고 호스트의 IP 가 모두 공개 주소일 때 첫 IP, 아니면 null.
     * IP 하나라도 공개 주소가 아니면 열지 않는다 (DNS 가 여러 IP 를 줄 때 내부 IP 가 섞인 경우)
     */
    private function getPublicIp(string $url): ?string
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $port = parse_url($url, PHP_URL_PORT);

        if (!array_key_exists($scheme, self::DEFAULT_PORTS) || ($port !== null && $port !== self::DEFAULT_PORTS[$scheme])) {
            return null;
        }

        $host = self::getHost($url);

        if ($host === '') {
            return null;
        }

        $ips = $this->hostResolver->resolve($host);
        $isAllPublic = $ips !== [] && collect($ips)->every(fn (string $ip) => self::isPublicIp($ip));

        return $isAllPublic ? $ips[0] : null;
    }

    /*
     * 공개 주소인지. 사설, 루프백, 링크 로컬, CGNAT(100.64/10), 문서용, 예약 대역은 아니다 (FILTER_FLAG_GLOBAL_RANGE, PHP 8.2)
     * IPv4 를 품은 IPv6(::ffff:127.0.0.1, ::127.0.0.1, NAT64 64:ff9b::7f00:1)는 그 IPv4 로 연결되기도 해서 공개 주소로 보지 않는다
     */
    private static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return true;
        }

        $bytes = inet_pton($ip);

        return !Str::startsWith($bytes, str_repeat("\0", 10)) && !Str::startsWith($bytes, "\x00\x64\xff\x9b");
    }

    private static function parseHtml(string $html, string $pageUrl): array
    {
        $document = new \DOMDocument();
        $previousErrorSetting = libxml_use_internal_errors(true);
        // 인코딩 선언이 없으면 DOMDocument 가 ISO-8859-1 로 읽어 한글이 깨진다. toUtf8 로 바꾼 뒤 UTF-8 로 읽게 한다
        $document->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrorSetting);

        $xpath = new \DOMXPath($document);
        $metaContent = fn (string $attribute, string $name) => self::toText($xpath->evaluate("string(//meta[@{$attribute}='{$name}']/@content)"));

        return [
            'title' => $metaContent('property', 'og:title') ?? $metaContent('name', 'twitter:title') ?? self::toText($xpath->evaluate('string(//title)')),
            'site_name' => $metaContent('property', 'og:site_name'),
            'image_url' => self::toAbsoluteUrl($metaContent('property', 'og:image') ?? $metaContent('name', 'twitter:image'), $pageUrl),
        ];
    }

    /*
     * 응답 헤더나 HTML 의 charset 이 UTF-8 이 아니면 UTF-8 로 바꾼다 (EUC-KR, CP949 사이트). 모르는 charset 이면 그대로 둔다
     *   CP949 처럼 별칭으로 적힌 charset 도 mbstring 이 알면 바꾼다. mbstring 이 모르는 이름이면 ValueError 를 내서 그대로 둔다
     * 바꾼 뒤에는 HTML 안의 charset 선언도 UTF-8 로 고친다. 그대로 두면 DOMDocument 가 선언을 따라 다시 EUC-KR 로 읽어 글자가 깨진다
     */
    private static function toUtf8(string $html, string $contentType): string
    {
        $metaCharsetPattern = '/(<meta[^>]+charset=["\']?)([\w-]+)/i';
        preg_match('/charset=["\']?([\w-]+)/i', $contentType, $headerMatch);
        preg_match($metaCharsetPattern, $html, $metaMatch);
        $charset = strtoupper($headerMatch[1] ?? $metaMatch[2] ?? 'UTF-8');

        if ($charset === 'UTF-8') {
            return $html;
        }

        try {
            $utf8Html = mb_convert_encoding($html, 'UTF-8', $charset);
        } catch (\ValueError) {
            return $html;
        }

        return preg_replace($metaCharsetPattern, '${1}UTF-8', $utf8Html);
    }

    // 앞뒤 공백을 지우고 길면 자른 글자. 비었으면 null
    private static function toText(mixed $value): ?string
    {
        $text = is_string($value) ? trim(preg_replace('/\s+/u', ' ', $value)) : '';

        return $text === '' ? null : Str::limit($text, self::MAX_TEXT_LENGTH);
    }

    // http, https 주소만 받는다. 아니면 null
    private static function toHttpUrl(mixed $value): ?string
    {
        if (!is_string($value) || !in_array(strtolower((string) parse_url($value, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            return null;
        }

        return $value;
    }

    // 상대 주소(/image.jpg, //cdn.example.com/a.jpg)를 그 페이지 기준 절대 주소로. http, https 가 아니면 null
    private static function toAbsoluteUrl(?string $value, string $pageUrl): ?string
    {
        if ($value === null) {
            return null;
        }

        if (Str::startsWith($value, '//')) {
            return self::toHttpUrl(parse_url($pageUrl, PHP_URL_SCHEME) . ':' . $value);
        }

        if (parse_url($value, PHP_URL_SCHEME) !== null) {
            return self::toHttpUrl($value);
        }

        $origin = parse_url($pageUrl, PHP_URL_SCHEME) . '://' . parse_url($pageUrl, PHP_URL_HOST);

        if (Str::startsWith($value, '/')) {
            return $origin . $value;
        }

        $path = (string) parse_url($pageUrl, PHP_URL_PATH);
        $directory = Str::contains($path, '/') ? Str::beforeLast($path, '/') : '';

        return $origin . $directory . '/' . $value;
    }

    // 소문자 호스트. IPv6 주소의 대괄호는 뗀다
    private static function getHost(string $url): string
    {
        return strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
    }
}
