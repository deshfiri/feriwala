<?php

namespace App\Domain\Account\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\PreferredDomainExtensions;
use App\Integrations\Dns\DomainRegistrationLookup;
use Illuminate\Support\Facades\DB;

/**
 * Whether a preferred domain can be had (D39 step 6, D113): a valid name on an
 * extension Banij offers, not asked for or held by another partner on Banij,
 * and not registered to anyone, as its registry says ({@see
 * DomainRegistrationLookup}). Where the registry cannot say, the answer is
 * "unknown" and staff confirm it during review, as before. Nothing is bought
 * until the application is approved (D9). Other names are offered with their
 * own answers, so a partner can choose one that is free.
 */
class PreferredDomainCheck
{
    public const STATUS_INVALID = 'invalid';

    public const STATUS_TAKEN_ON_BANIJ = 'taken_on_banij';

    public const STATUS_AVAILABLE = 'available';

    public const STATUS_REGISTERED = 'registered';

    /** The registry did not say: staff confirm it by hand. */
    public const STATUS_UNKNOWN = 'unknown';

    public function __construct(
        protected PreferredDomainExtensions $extensions,
        protected DomainRegistrationLookup $registry,
    ) {}

    /**
     * @return array{domain: string|null, status: string, reason: string|null, suggestions: list<array{name: string, extension: string, domain: string, status: string}>}
     */
    public function check(BusinessAccount $account, string $name, string $extension): array
    {
        $name = mb_strtolower(trim($name));
        $extension = PreferredDomainExtensions::normalise($extension);

        if (preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $name) !== 1) {
            return ['domain' => null, 'status' => self::STATUS_INVALID, 'reason' => __('onboarding.refused.domain_name_invalid'), 'suggestions' => []];
        }

        if ($extension === null || ! $this->extensions->allows($extension)) {
            return ['domain' => null, 'status' => self::STATUS_INVALID, 'reason' => __('onboarding.refused.extension_not_offered'), 'suggestions' => []];
        }

        $domain = $name.$extension;
        $candidates = $this->candidates($name, $extension);
        $onBanij = $this->takenOnBanij($account, [$domain, ...array_map(fn (array $candidate) => $candidate[0].$candidate[1], $candidates)]);
        $registered = $this->registry->lookup(array_values(array_diff([$domain, ...array_map(fn (array $candidate) => $candidate[0].$candidate[1], $candidates)], $onBanij)));
        $status = fn (string $domain): string => in_array($domain, $onBanij, true)
            ? self::STATUS_TAKEN_ON_BANIJ
            : match ($registered[$domain] ?? DomainRegistrationLookup::UNKNOWN) {
                DomainRegistrationLookup::AVAILABLE => self::STATUS_AVAILABLE,
                DomainRegistrationLookup::REGISTERED => self::STATUS_REGISTERED,
                default => self::STATUS_UNKNOWN,
            };

        return [
            'domain' => $domain,
            'status' => $status($domain),
            'reason' => null,
            // Only names that can be had are worth offering.
            'suggestions' => array_values(array_filter(array_map(fn (array $candidate) => [
                'name' => $candidate[0],
                'extension' => $candidate[1],
                'domain' => $candidate[0].$candidate[1],
                'status' => $status($candidate[0].$candidate[1]),
            ], $candidates), fn (array $suggestion) => $suggestion['status'] === self::STATUS_AVAILABLE)),
        ];
    }

    /**
     * Which of these domains another partner on Banij has asked for or holds.
     *
     * @param  list<string>  $domains
     * @return list<string>
     */
    protected function takenOnBanij(BusinessAccount $account, array $domains): array
    {
        return array_values(array_filter($domains, fn (string $domain) => $this->statusOf($account, $domain) === self::STATUS_TAKEN_ON_BANIJ));
    }

    /** Asked for or held by another partner on Banij; otherwise not known here. */
    protected function statusOf(BusinessAccount $account, string $domain): string
    {
        $requestedByAnother = BusinessAccount::query()
            ->whereKeyNot($account->id)
            ->whereRaw('lower(preferred_domain_name || preferred_domain_extension) = ?', [$domain])
            ->exists();

        $heldOnBanij = DB::table('website_domains')->whereRaw('lower(domain) = ?', [$domain])->exists()
            || DB::table('websites')->where(fn ($query) => $query
                ->whereRaw('lower(domain) = ?', [$domain])
                ->orWhereRaw('lower(requested_address) = ?', [$domain]))
                ->exists();

        return $requestedByAnother || $heldOnBanij ? self::STATUS_TAKEN_ON_BANIJ : self::STATUS_UNKNOWN;
    }

    /**
     * The same name on the other offered extensions, then a few common
     * variations on the chosen one.
     *
     * @return list<array{0: string, 1: string}>
     */
    protected function candidates(string $name, string $extension): array
    {
        $candidates = [];

        foreach ($this->extensions->enabled() as $other) {
            if ($other !== $extension) {
                $candidates[] = [$name, $other];
            }
        }

        foreach (['shop', 'store', 'bd', 'online'] as $suffix) {
            $variant = mb_substr($name, 0, 63 - mb_strlen($suffix) - 1).'-'.$suffix;

            if (preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $variant) === 1) {
                $candidates[] = [$variant, $extension];
            }
        }

        return array_slice($candidates, 0, 6);
    }
}
