<?php

namespace App\Services\Ai\Gateway;

use Illuminate\Support\Facades\Cache;

/**
 * IP addresses of a domain name (A and AAAA records), kept 5 minutes so that
 * a gateway request does not wait for the DNS each time. A name that does not
 * resolve gives no address (the request is then refused).
 */
class HostResolver
{
    public const int CACHE_SECONDS = 300;

    /**
     * @return list<string>
     */
    public function resolve(string $host): array
    {
        return Cache::remember('ai-gateway-host:'.$host, self::CACHE_SECONDS, function () use ($host): array {
            $ipv4 = gethostbynamel($host) ?: [];
            $ipv6 = array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6');

            return array_values(array_unique([...$ipv4, ...$ipv6]));
        });
    }
}
