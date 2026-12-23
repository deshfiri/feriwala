<?php

namespace App\Integrations\Dns;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Whether a domain is registered to anyone, anywhere (D113).
 *
 * Asked of the registry itself over RDAP, the open, free successor of WHOIS:
 * which registry answers for which ending comes from IANA's list. A registry
 * that knows the domain answers 200, and one that does not answers 404. An
 * ending with no RDAP service (`.bd` among them) is asked of DNS instead: a
 * domain with name servers is registered; one without may still be, so it is
 * "unknown" rather than free. Nothing is reserved or bought by asking.
 */
class DomainRegistrationLookup
{
    public const AVAILABLE = 'available';

    public const REGISTERED = 'registered';

    /** No answer either way: staff confirm by hand, as before. */
    public const UNKNOWN = 'unknown';

    protected const BOOTSTRAP = 'https://data.iana.org/rdap/dns.json';

    protected const SECONDS = 4;

    /**
     * @param  list<string>  $domains  lower-case, e.g. ['rahim.shop']
     * @return array<string, string> one of the three answers for each
     */
    public function lookup(array $domains): array
    {
        $answers = [];
        $asked = [];

        foreach (array_unique($domains) as $domain) {
            $cached = Cache::get($this->cacheKey($domain));

            if (is_string($cached)) {
                $answers[$domain] = $cached;

                continue;
            }

            $server = $this->rdapServer($domain);

            if ($server === null) {
                $answers[$domain] = $this->remember($domain, $this->byNameServers($domain));
            } else {
                $asked[$domain] = $server.'domain/'.rawurlencode($domain);
            }
        }

        if ($asked !== []) {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (string $domain, string $url) => $pool->as($domain)->timeout(self::SECONDS)->withHeaders(['Accept' => 'application/rdap+json'])->get($url),
                array_keys($asked),
                $asked,
            ));

            foreach (array_keys($asked) as $domain) {
                $response = $responses[$domain] ?? null;

                $answers[$domain] = $this->remember($domain, match (true) {
                    ! $response instanceof Response => self::UNKNOWN,
                    $response->status() === 404 => self::AVAILABLE,
                    $response->successful() => self::REGISTERED,
                    default => self::UNKNOWN,
                });
            }
        }

        return $answers;
    }

    /**
     * Name servers through the system resolver; a test replaces this.
     *
     * @return list<string>
     */
    protected function nameServers(string $domain): array
    {
        $records = @dns_get_record($domain, DNS_NS);

        return is_array($records) ? array_values(array_filter(array_map(fn ($record) => $record['target'] ?? null, $records))) : [];
    }

    protected function byNameServers(string $domain): string
    {
        try {
            return $this->nameServers($domain) === [] ? self::UNKNOWN : self::REGISTERED;
        } catch (Throwable) {
            return self::UNKNOWN;
        }
    }

    /** The RDAP service for the domain's ending, from IANA's list, kept a day. */
    protected function rdapServer(string $domain): ?string
    {
        $services = Cache::remember('domains:rdap-bootstrap', now()->addDay(), function (): array {
            try {
                $map = [];

                foreach ((array) Http::timeout(self::SECONDS)->get(self::BOOTSTRAP)->throw()->json('services', []) as $service) {
                    foreach ((array) ($service[0] ?? []) as $tld) {
                        if (is_string($tld) && is_string($service[1][0] ?? null)) {
                            $map[strtolower($tld)] = rtrim($service[1][0], '/').'/';
                        }
                    }
                }

                return $map;
            } catch (Throwable) {
                return [];
            }
        });

        // A list that could not be fetched is not kept for a day.
        if ($services === []) {
            Cache::forget('domains:rdap-bootstrap');
        }

        $tld = strtolower((string) substr((string) strrchr('.'.$domain, '.'), 1));

        return $services[$tld] ?? null;
    }

    /** Kept ten minutes, so checking again, or suggestions, do not ask twice. */
    protected function remember(string $domain, string $answer): string
    {
        if ($answer !== self::UNKNOWN) {
            Cache::put($this->cacheKey($domain), $answer, now()->addMinutes(10));
        }

        return $answer;
    }

    protected function cacheKey(string $domain): string
    {
        return 'domains:registered:'.sha1($domain);
    }
}
