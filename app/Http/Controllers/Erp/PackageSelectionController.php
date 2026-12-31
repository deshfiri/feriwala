<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Billing\Actions\CalculateActivationQuote;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\CouponPurchase;
use App\Domain\Package\Actions\SelectPackage;
use App\Domain\Package\Data\PackagePrice;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\Package;
use App\Domain\Package\PackageCard;
use App\Domain\Package\PackageComparison;
use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Package selection and comparison (§8.2).
 *
 * Every package shows its **total activation cost**, not just its own fee — the
 * registration fee is charged alongside it (§5.1), and a comparison that omits
 * it would understate every option by the same amount and surprise the user at
 * checkout.
 */
class PackageSelectionController extends Controller
{
    use ResolvesBusinessAccount;

    /**
     * Features shown side by side. A fixed list, so the comparison table has
     * the same rows for every package and a missing entitlement reads as
     * "not included" rather than vanishing.
     */
    public function index(Request $request, CalculateActivationQuote $quotes, PackageCard $cards, PackageComparison $comparison): Response
    {
        $account = $this->businessAccountFor($request);

        $selected = $account->packages()
            ->where('status', UserPackageStatus::PendingPayment)
            ->first();

        $listed = Package::query()
            ->publiclyListed()
            ->with(['features', 'buildsOn'])
            ->get();

        $packages = $listed
            ->map(function (Package $package) use ($quotes, $account, $cards) {
                $at = CarbonImmutable::now();
                $quote = $quotes->handle($package, account: $account, at: $at);
                $price = $package->price(CouponPurchase::Activation, $at);
                // The same total without the offer, to strike through beside it (D156).
                $regular = $price->isOnOffer()
                    ? $quotes->handle($package, account: $account, at: $at, withOffer: false)->total()
                    : null;
                $registration = $quote->amountFor(AllocationType::RegistrationFee);
                $deposit = $quote->amountFor(AllocationType::WalletDeposit);

                return [
                    'slug' => $package->slug,
                    'name' => $package->name,
                    'short_description' => $package->short_description,
                    // The included services and applicable terms, in the
                    // admin's own words (D39 step 2).
                    'description' => $package->description,
                    'fee' => $package->fee->jsonSerialize(),

                    // What they will actually pay today.
                    'activation_total' => $quote->total()->jsonSerialize(),

                    // The offer, with the percentage off the total shown, so
                    // the badge is true of the two figures beside it.
                    'offer' => $regular === null ? null : [
                        'regular_total' => $regular->jsonSerialize(),
                        'percent_off' => PackagePrice::percentOff($regular, $quote->total()),
                        'ends_label' => $price->offer()['ends_label'] ?? null,
                    ],

                    // The parts of today's total besides the package itself,
                    // so the card can say what the figure is made of.
                    'registration_fee' => $registration->isPositive() ? $registration->jsonSerialize() : null,
                    'wallet_deposit' => $deposit->isPositive() ? $deposit->jsonSerialize() : null,

                    'validity_days' => $package->validity_days,
                    'required_deposit' => $package->required_deposit->jsonSerialize(),

                    // What the card says, in the partner's language (D136).
                    'card' => $cards->present($package),
                ];
            })
            ->all();

        return Inertia::render('onboarding/packages', [
            'packages' => $packages,
            // Every package side by side, row by row (D136).
            'comparison' => $comparison->rows($listed->all()),
            'selected_slug' => $selected?->package?->slug,
        ]);
    }

    public function select(
        Request $request,
        Package $package,
        SelectPackage $select,
    ): RedirectResponse {
        $account = $this->businessAccountFor($request);

        try {
            $select->handle($account, $package);
        } catch (RuntimeException $refused) {
            Inertia::flash('toast', ['type' => 'info', 'message' => $refused->getMessage()]);

            return to_route('onboarding.status');
        }

        return to_route('checkout.show');
    }
}
