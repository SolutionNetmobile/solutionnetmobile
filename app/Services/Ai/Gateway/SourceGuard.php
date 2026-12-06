<?php

namespace App\Services\Ai\Gateway;

use App\Models\AiCustomer;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Where a customer's token may be used from: its allowed sources are IP
 * addresses, ranges (CIDR) or domain names, whose current addresses are
 * allowed. No source listed: no restriction.
 */
class SourceGuard
{
    public const int MAX_SOURCES = 20;

    public function __construct(private readonly HostResolver $resolver) {}

    public function allows(AiCustomer $customer, ?string $ip): bool
    {
        $sources = $customer->allowed_sources ?? [];

        if ($sources === []) {
            return true;
        }

        if ($ip === null || $ip === '') {
            return false;
        }

        $addresses = [];

        foreach ($sources as $source) {
            $addresses = [...$addresses, ...(self::isDomain($source) ? $this->resolver->resolve($source) : [$source])];
        }

        return $addresses !== [] && IpUtils::checkIp($ip, $addresses);
    }

    /**
     * An IP address, a range in CIDR notation, or a domain name.
     */
    public static function isValid(string $source): bool
    {
        return self::isAddress($source) || self::isDomain($source);
    }

    public static function isDomain(string $source): bool
    {
        return str_contains($source, '.')
            && preg_match('/^[0-9.]+$/', $source) !== 1
            && ! str_contains($source, ':')
            && filter_var($source, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    private static function isAddress(string $source): bool
    {
        [$address, $prefix] = array_pad(explode('/', $source, 2), 2, null);

        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if ($prefix === null) {
            return true;
        }

        $maxPrefix = str_contains($address, ':') ? 128 : 32;

        return ctype_digit($prefix) && (int) $prefix <= $maxPrefix;
    }
}
