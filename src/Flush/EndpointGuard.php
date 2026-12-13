<?php

declare(strict_types=1);

namespace IndianOpinion\IndexNowBatch\Flush;

/**
 * Keeps the IndexNow request off loopback, private and reserved addresses.
 *
 * An IndexNow endpoint is a public search engine service. A loopback or
 * private address is never a real endpoint, and sending the batch there
 * would let anyone who can change the endpoint make the server post to
 * its own network. A site that relays through a local service sets
 * INDEXNOW_BATCH_ALLOW_LOCAL_ENDPOINT in wp-config.php.
 */
final class EndpointGuard
{
    /** @var callable(string): list<string> */
    private $resolver;

    /**
     * @param (callable(string): list<string>)|null $resolver Returns the
     *        addresses a host name resolves to. Defaults to DNS.
     */
    public function __construct(private bool $allowLocal, ?callable $resolver = null)
    {
        $this->resolver = $resolver ?? [self::class, 'resolve'];
    }

    public function allowsLocal(): bool
    {
        return $this->allowLocal;
    }

    /**
     * Why the endpoint must not be used, or null when it may be. Resolves
     * the host name, so call it once per send, not on every request.
     */
    public function refusal(string $url): ?string
    {
        if ($this->allowLocal) {
            return null;
        }
        $host = self::host($url);
        if (self::isLocalName($host)) {
            return 'endpoint host is a loopback, private or reserved address; not sent';
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return null;
        }
        $addresses = ($this->resolver)($host);
        if ($addresses === []) {
            return 'endpoint host did not resolve; not sent';
        }
        foreach ($addresses as $address) {
            if (!self::isPublicIp($address)) {
                return 'endpoint host resolves to a loopback, private or reserved address; not sent';
            }
        }

        return null;
    }

    /**
     * Whether the URL's host is plainly local without a DNS lookup: a
     * loopback, private or reserved IP literal, `localhost`, a
     * `.localhost` name, or a numeric host that is not a dotted IPv4
     * address (such as `2130706433` or `0x7f.1`, which resolvers read as
     * 127.0.0.1).
     */
    public static function isLocalUrl(string $url): bool
    {
        return self::isLocalName(self::host($url));
    }

    public static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $lower = strtolower($ip);
            // IPv4-mapped (::ffff:a.b.c.d) and unique local (fc00::/7).
            if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/', $lower, $m) === 1) {
                return self::isPublicIp($m[1]);
            }

            return preg_match('/^f[cd][0-9a-f]{0,2}:/', $lower) !== 1;
        }
        $long = ip2long($ip);
        if ($long === false) {
            return false;
        }
        // Shared address space 100.64.0.0/10 and benchmarking 198.18.0.0/15.
        foreach ([['100.64.0.0', 10], ['198.18.0.0', 15]] as [$base, $bits]) {
            $mask = -1 << (32 - $bits);
            if (($long & $mask) === ((int) ip2long($base) & $mask)) {
                return false;
            }
        }

        return true;
    }

    private static function host(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        $host = is_string($host) ? strtolower(rtrim($host, '.')) : '';

        return trim($host, '[]');
    }

    private static function isLocalName(string $host): bool
    {
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost')) {
            return true;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return !self::isPublicIp($host);
        }

        return preg_match('/^(0x[0-9a-f]+|[0-9]+)(\.(0x[0-9a-f]+|[0-9]+))*$/', $host) === 1;
    }

    /**
     * IPv4 and IPv6 addresses of a host name.
     *
     * @return list<string>
     */
    public static function resolve(string $host): array
    {
        $addresses = gethostbynamel($host);
        $addresses = is_array($addresses) ? $addresses : [];
        if (function_exists('dns_get_record')) {
            // dns_get_record() warns when the lookup fails; the warning is
            // not useful here, an empty answer is.
            set_error_handler(static fn (): bool => true);
            try {
                $records = dns_get_record($host, DNS_AAAA);
            } finally {
                restore_error_handler();
            }
            foreach (is_array($records) ? $records : [] as $record) {
                if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                    $addresses[] = $record['ipv6'];
                }
            }
        }

        return array_values(array_unique($addresses));
    }
}
