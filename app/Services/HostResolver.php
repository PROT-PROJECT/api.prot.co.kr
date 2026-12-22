<?php

namespace App\Services;

/*
 * 호스트 이름의 IP 주소들 (링크 미리보기가 주소를 읽기 전에 내부망 주소인지 확인한다, LinkPreview).
 * 테스트는 이 클래스를 바꿔 끼워 DNS 를 묻지 않는다
 */
class HostResolver
{
    // 호스트의 IPv4, IPv6 주소. 호스트가 이미 IP 면 그 IP 하나, 찾지 못하면 빈 배열
    public function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        // DNS 서버가 실패하면(SERVFAIL, 시간 초과) dns_get_record 가 경고를 내고 Laravel 이 예외로 바꾼다. 찾지 못한 호스트와 같게 빈 배열로 둔다
        try {
            $records = dns_get_record($host, DNS_A | DNS_AAAA);
        } catch (\ErrorException) {
            return [];
        }

        if ($records === false) {
            return [];
        }

        return collect($records)
            ->map(fn (array $record) => $record['ip'] ?? $record['ipv6'] ?? null)
            ->filter()
            ->values()
            ->all();
    }
}
