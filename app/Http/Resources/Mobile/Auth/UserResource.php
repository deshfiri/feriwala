<?php

namespace App\Http\Resources\Mobile\Auth;

use App\Domain\Package\Entitlements;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Restriction\FeatureRestrictions;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The signed-in person, as the mobile app needs to know them.
 *
 * Identity and the state of their business only. Nothing about the wallet,
 * ledger or KYC leaves here; those have their own endpoints and their own
 * authorisation.
 *
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $account = $this->businessAccount;

        return [
            /** Opaque public identifier (ULID). */
            'id' => $this->public_id,
            'name' => $this->name,
            'email' => $this->email,
            'mobile' => $this->mobile,
            /** Preferred language, `en` or `bn`. */
            'locale' => $this->locale,
            'email_verified' => $this->email_verified_at !== null,
            'mobile_verified' => $this->mobile_verified_at !== null,
            'two_factor_enabled' => $this->hasEnabledTwoFactorAuthentication(),
            /** @var string Whether this login may use the platform: `active`, `suspended`, … */
            'identity_status' => $this->identity_status->value,
            /** @var list<string> Platform (staff) roles held by this login; empty for a business user. */
            'platform_roles' => $this->roles->pluck('name')->values()->all(),
            /** @var array{id: string, name: string, status: string, is_activated: bool, allows_partner_selling: bool}|null The person's business account; null for platform staff and invitees. `allows_partner_selling` is false for a package without Partner Selling (Banij Wholesale): the app hides My Products and Partner Selling, as the web does. */
            'business_account' => $account === null ? null : [
                'id' => $account->public_id,
                'name' => $account->name,
                'status' => $account->status->value,
                'is_activated' => $account->isActivated(),
                'allows_partner_selling' => $account->canTransact()
                    && app(Entitlements::class)->allows($account, PackageFeature::PartnerSellingEnabled),
            ],
            /**
             * @var list<array{feature: string, ends_at: string|null}> Features staff have restricted for the business, and when each ends (null: until removed). The app draws a lock on them; the API refuses them with `403 feature_restricted` (D137).
             */
            'restrictions' => app(FeatureRestrictions::class)->forScreens($account),
        ];
    }
}
