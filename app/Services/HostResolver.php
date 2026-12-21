<?php

namespace App\Services;

class HostResolver
{
    public function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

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
