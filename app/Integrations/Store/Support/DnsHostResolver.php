<?php

namespace App\Integrations\Store\Support;

use App\Integrations\Store\Contracts\HostResolver;
use Illuminate\Contracts\Cache\Factory as CacheFactory;

/**
 * The real resolver: the system's DNS, A and AAAA records both (D29).
 */
class DnsHostResolver implements HostResolver
{
    /** How long the last answer is used when a lookup fails for a moment. */
    public const KEEP_LAST_ANSWER_MINUTES = 10;

    public function __construct(
        private readonly CacheFactory $cache,
    ) {}

    /**
     * A and AAAA are asked for apart (D84): a domain whose DNS fails one kind
     * used to fail the whole lookup. When both fail for a moment, the last
     * answer of the last ten minutes is used; every address is still checked
     * by the caller, so nothing private gets through.
     */
    public function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $key = 'dns-last-answer:'.strtolower($host);
        $v4 = $this->lookup($host, DNS_A);
        $v6 = $this->lookup($host, DNS_AAAA);

        if (! is_array($v4) && ! is_array($v6)) {
            $last = $this->cache->store()->get($key);

            return is_array($last) ? array_values(array_filter($last, 'is_string')) : [];
        }

        $addresses = [];

        foreach ([...(is_array($v4) ? $v4 : []), ...(is_array($v6) ? $v6 : [])] as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;

            if (is_string($address)) {
                $addresses[] = $address;
            }
        }

        $addresses = array_values(array_unique($addresses));

        if ($addresses !== []) {
            $this->cache->store()->put($key, $addresses, now()->addMinutes(self::KEEP_LAST_ANSWER_MINUTES));
        }

        return $addresses;
    }

    /**
     * One kind of record; false when the lookup itself failed (a timeout, a
     * server failure), as opposed to an answer with none.
     *
     * @return array<int, array<string, mixed>>|false
     */
    protected function lookup(string $host, int $type): array|false
    {
        return @dns_get_record($host, $type);
    }
}
