<?php

namespace App\Domain\Billing\Enums;

/**
 * What a payment is for (§26.3).
 */
enum PaymentPurpose: string
{
    case Activation = 'activation';
    case PackageRenewal = 'package_renewal';
    case PackageUpgrade = 'package_upgrade';

    /**
     * Moving to a smaller package (§8.3).
     *
     * Its own purpose rather than folded into renewal or upgrade: a downgrade
     * takes effect at the end of the term rather than at once, so the payment
     * unlocks something different, and a report separating "moved up" from
     * "moved down" is reading revenue that means different things.
     */
    case PackageDowngrade = 'package_downgrade';
    case WholesaleOrder = 'wholesale_order';
    case WebsiteOrder = 'website_order';
    case WalletDeposit = 'wallet_deposit';
    case WalletTopUp = 'wallet_top_up';
    case WebsiteSetup = 'website_setup';
    case DomainCharge = 'domain_charge';
    case HostingCharge = 'hosting_charge';
    case MaintenanceCharge = 'maintenance_charge';
    // What a customer pays online for an exchange: a dearer replacement, and the delivery when it is theirs (D35, amended 2027-01-16).
    case ExchangeDifference = 'exchange_difference';
    // What a change to a paid wholesale order adds to it (D71).
    case WholesaleAdjustment = 'wholesale_adjustment';

    public function label(): string
    {
        return match ($this) {
            self::Activation => 'Account activation',
            self::PackageRenewal => 'Package renewal',
            self::PackageUpgrade => 'Package upgrade',
            self::PackageDowngrade => 'Package downgrade',
            self::WholesaleOrder => 'Wholesale order',
            self::WebsiteOrder => 'Website order',
            self::WalletDeposit => 'Wallet deposit',
            self::WalletTopUp => 'Wallet top-up',
            self::WebsiteSetup => 'Website setup',
            self::DomainCharge => 'Domain',
            self::HostingCharge => 'Hosting',
            self::MaintenanceCharge => 'Maintenance',
            self::ExchangeDifference => 'Exchange payment',
            self::WholesaleAdjustment => 'Wholesale order change',
        };
    }

    /**
     * Whether the module this payment unlocks has been built.
     *
     * §26.3 lists twelve purposes and the platform is being built in phases, so
     * for a while some of these are real payments with nothing on the other side
     * yet. Saying which is which out loud is what stops a settled payment for an
     * unbuilt module looking like a payment that did nothing wrong by accident.
     *
     * A settlement for one of these still records everything — the money, the
     * verification, the receipt — and flags itself for a person rather than
     * quietly succeeding.
     */
    public function isDeliverable(): bool
    {
        return match ($this) {
            // Built, with a consequence wired to settlement.
            self::Activation,
            self::PackageRenewal,
            self::PackageUpgrade,
            self::PackageDowngrade,
            // Settling confirms the ERP wholesale order it pays for (P4-9),
            // or the website order a customer placed (P5-23).
            self::WholesaleOrder,
            self::WebsiteOrder,
            self::WalletDeposit,
            self::WalletTopUp,
            // Settling marks the exchange paid, and its replacement free to go (D35).
            self::ExchangeDifference,
            // Settling applies the change it pays for, or gives the money back (D71).
            self::WholesaleAdjustment => true,

            /*
             * Not taken through a gateway. Website setup and its recurring
             * charges are charged to the account's wallet (P5-10), and a
             * gateway payment for one through any route that exists today is
             * asserted not to happen rather than assumed.
             */
            self::WebsiteSetup,
            self::DomainCharge,
            self::HostingCharge,
            self::MaintenanceCharge => false,
        };
    }

    /**
     * Whether settling this payment puts money into the account's own wallet
     * (§23.1) -- the two purposes the wallet top-up screen starts, and the ones
     * that come back to its result page rather than to activation.
     */
    public function fundsWallet(): bool
    {
        return $this === self::WalletDeposit || $this === self::WalletTopUp;
    }

    /**
     * Whether the invoice is issued when the payment is recorded (§8.2).
     *
     * An activation, renewal or top-up invoice is what somebody is asked to pay,
     * so it exists before the money does. An order's invoice — wholesale or
     * website — is a record of a sale, issued once the payment has settled and
     * the order is paid (P4-11) — an order nobody paid for never carries one.
     * An exchange's payment is no sale at all (D35, amended 2027-01-16): the
     * original sale stands, so it never carries an invoice of its own. A change to a
     * paid wholesale order has its invoice once the change is paid and applied (D71).
     */
    public function issuesInvoiceWhenRecorded(): bool
    {
        return ! $this->paysForOrder() && $this !== self::ExchangeDifference && $this !== self::WholesaleAdjustment;
    }

    /**
     * Whether this payment is for an order, whose own lifecycle — stock held,
     * a payment window, confirmation on settlement — decides what it does.
     */
    public function paysForOrder(): bool
    {
        return $this === self::WholesaleOrder || $this === self::WebsiteOrder;
    }

    /**
     * Whether money for this that arrives after it was closed goes where it belongs
     * by itself (D146): back, for an order or a change that did not go ahead; into the
     * wallet, for a top-up.
     *
     * Money for a package or an activation waits for a person, who may still give it.
     * So does what a customer pays for an exchange, which may still go on.
     */
    public function placesLateMoney(): bool
    {
        return match ($this) {
            self::WholesaleOrder,
            self::WebsiteOrder,
            self::WholesaleAdjustment,
            self::WalletDeposit,
            self::WalletTopUp => true,

            self::Activation,
            self::PackageRenewal,
            self::PackageUpgrade,
            self::PackageDowngrade,
            self::ExchangeDifference,
            self::WebsiteSetup,
            self::DomainCharge,
            self::HostingCharge,
            self::MaintenanceCharge => false,
        };
    }

    /**
     * Whether the account the payment is recorded against is the one paying.
     *
     * A website order's money comes from the shop's customer, not from the
     * partner whose shop it is: it belongs to the partner's records of sales,
     * never to what the partner has paid Banij (§8.2, §17). So does what a
     * customer pays for an exchange (D35, amended 2027-01-16).
     */
    public function isPaidByAccount(): bool
    {
        return $this !== self::WebsiteOrder && $this !== self::ExchangeDifference;
    }

    /**
     * Whether this is a checkout the account itself goes through, and so one
     * that comes back to the account's own return pages.
     *
     * Never an order's payment, which returns to addresses that name its order,
     * nor what a shop's customer pays for an exchange (D35, amended
     * 2027-01-16), which returns them to the shop. Neither is ever "the payment
     * this account was in the middle of".
     */
    public function isAccountCheckout(): bool
    {
        return ! $this->paysForOrder() && $this !== self::ExchangeDifference && $this !== self::WholesaleAdjustment;
    }

    /**
     * The purposes that are not the account's own checkouts ({@see isAccountCheckout()}).
     *
     * @return list<self>
     */
    public static function notAccountCheckouts(): array
    {
        return array_values(array_filter(self::cases(), fn (self $purpose) => ! $purpose->isAccountCheckout()));
    }

    /**
     * Whether settling this puts money **into** the account's wallet (§23.1).
     *
     * Two of the twelve do. Everything else is money paid *to* Banij, and
     * crediting a wallet for one of those would hand back what was just charged.
     */
    public function creditsWallet(): bool
    {
        return $this === self::WalletDeposit || $this === self::WalletTopUp;
    }
}
