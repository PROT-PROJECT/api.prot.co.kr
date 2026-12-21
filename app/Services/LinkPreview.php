<?php

namespace App\Services;

use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class LinkPreview
{
    const TIMEOUT_SECONDS = 5;

    const CONNECT_TIMEOUT_SECONDS = 3;

    const MAX_BODY_BYTES = 2 * 1024 * 1024;

    const MAX_REDIRECTS = 3;

    const CACHE_SECONDS = 86400;

    const EMPTY_CACHE_SECONDS = 600;

    const MAX_TEXT_LENGTH = 200;

    const USER_AGENT = 'Mozilla/5.0 (compatible; PROT-LinkPreview/1.0)';

    const YOUTUBE_OEMBED_URL = 'https://www.youtube.com/oembed';

    const YOUTUBE_HOSTS = ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'music.youtube.com', 'youtu.be'];

    const DEFAULT_PORTS = ['http' => 80, 'https' => 443];

    public function __construct(private HostResolver $hostResolver)
    {
    }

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

    private function readHtmlPage(string $url): array
    {
        $page = $this->fetchHtml($url);

        if ($page === null) {
            return [];
        }

        return self::parseHtml($page['html'], $page['url']);
    }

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

    private static function toText(mixed $value): ?string
    {
        $text = is_string($value) ? trim(preg_replace('/\s+/u', ' ', $value)) : '';

        return $text === '' ? null : Str::limit($text, self::MAX_TEXT_LENGTH);
    }

    private static function toHttpUrl(mixed $value): ?string
    {
        if (!is_string($value) || !in_array(strtolower((string) parse_url($value, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            return null;
        }

        return $value;
    }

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

    private static function getHost(string $url): string
    {
        return strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
    }
}
