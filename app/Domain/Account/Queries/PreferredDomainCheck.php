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
 * until the application is approved (D9).
 *
 * No other names are suggested (Project Owner, 2026-12-23): a partner whose
 * name is taken is told to add a prefix or suffix, or to choose another
 * extension, and checks again. `suggestions` stays in the answer, always
 * empty, so the mobile app reading it keeps working.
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
     * @return array{domain: string|null, status: string, reason: string|null, suggestions: array{}}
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
        $onBanij = $this->takenOnBanij($account, [$domain]);
        $registered = $onBanij === [] ? $this->registry->lookup([$domain]) : [];

        return [
            'domain' => $domain,
            'status' => $onBanij !== []
                ? self::STATUS_TAKEN_ON_BANIJ
                : match ($registered[$domain] ?? DomainRegistrationLookup::UNKNOWN) {
                    DomainRegistrationLookup::AVAILABLE => self::STATUS_AVAILABLE,
                    DomainRegistrationLookup::REGISTERED => self::STATUS_REGISTERED,
                    default => self::STATUS_UNKNOWN,
                },
            'reason' => null,
            'suggestions' => [],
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
}
