<?php

namespace App\Domain\Account;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Enums\GatewayOwnership;
use App\Domain\Catalog\WholesalePriceResolver;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Order\Data\WebsiteOrderQuote;
use App\Domain\Order\Exceptions\OrderRevisionRefused;
use App\Domain\Order\Exceptions\WebsiteOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Support\Money\Money;

/**
 * The one place the two account types differ.
 *
 * Conditional and Non-Conditional accounts share every feature: the same
 * catalogue, product selection, website management, central stock, pricing
 * rules, payment gateways, order workflows, and the same financial treatment
 * of each order line (a line filled from central stock defers its product
 * cost to the sale's proceeds, whatever the type).
 *
 * The only difference: a **Conditional** account must hold enough in its
 * wallet to cover an order's wholesale product price and its delivery charge
 * before the order is taken — an order through its website, or one it enters
 * itself in the Partner Panel (both are placed by {@see PlaceWebsiteOrder}).
 * Only lines filled from central stock count towards the product price: stock
 * the account already bought was paid for when it bought it.
 *
 * An order the shopper pays online through **Banij's** gateway needs no
 * wallet cover: Banij receives the whole amount, product and delivery, and an
 * unpaid order simply expires. Cash on delivery, and an online payment to the
 * partner's own gateway (where the money reaches the partner, not Banij), are
 * checked.
 *
 * This is a check, not a charge. Nothing is deducted or held here; every
 * payment, deduction, profit and settlement stays exactly as it was.
 */
class AccountTypeRules
{
    public function __construct(protected WholesalePriceResolver $wholesalePrices) {}

    public function requiresWalletCover(BusinessAccount $account): bool
    {
        return ! $account->isNonConditional();
    }

    /**
     * What a Conditional account's wallet must cover for this order: the
     * wholesale price of each line filled from central stock, plus delivery.
     *
     * @param  array<int, StockReservation>  $reservations  by line position
     */
    public function walletCoverFor(WebsiteOrderQuote $quote, array $reservations): Money
    {
        $required = $quote->delivery;

        foreach ($quote->lines as $position => $line) {
            $reservation = $reservations[$position] ?? null;

            if ($reservation !== null && $reservation->isPartnerSourced()) {
                continue;
            }

            $required = $required->plus(
                $this->wholesalePrices->calculatedUnitPrice($line->product, $line->variant, $line->quantity)->multipliedBy($line->quantity),
            );
        }

        return $required;
    }

    /**
     * Refuse the order when a Conditional account's wallet cannot cover it.
     * Does nothing for a Non-Conditional account, nor for an order paid online
     * through Banij's own gateway.
     *
     * @param  array<int, StockReservation>  $reservations  by line position
     * @param  GatewayOwnership|null  $paidOnlineTo  whose gateway the shopper pays; null for cash on delivery
     *
     * @throws WebsiteOrderRefused
     */
    public function assertCanTakeOrder(BusinessAccount $account, WebsiteOrderQuote $quote, array $reservations, ?GatewayOwnership $paidOnlineTo = null): void
    {
        if (! $this->requiresWalletCover($account) || $paidOnlineTo === GatewayOwnership::Platform) {
            return;
        }

        $required = $this->walletCoverFor($quote, $reservations);

        if (WalletPaymentMethod::canCover($account, $required)) {
            return;
        }

        $available = WalletPaymentMethod::spendable($account, $required) ?? Money::zero($required->currency);

        throw WebsiteOrderRefused::insufficientPartnerBalance($required, $available);
    }

    /**
     * What a Conditional account's wallet must cover for an order as it stands
     * (D67): the wholesale price of every line filled from central stock, plus
     * the delivery charge. Lines from the Partner's own stock count for nothing.
     *
     * @param  iterable<OrderItem>  $items
     */
    public function walletCoverForItems(iterable $items, Money $delivery): Money
    {
        $required = $delivery;

        foreach ($items as $item) {
            if ($item->quantity < 1 || $item->stockReservation?->isPartnerSourced() === true) {
                continue;
            }

            $unit = $item->calculated_wholesale_unit_price
                ?? ($item->product === null ? null : $this->wholesalePrices->calculatedUnitPrice($item->product, $item->variant, $item->quantity));

            if ($unit !== null) {
                $required = $required->plus($unit->multipliedBy($item->quantity));
            }
        }

        return $required;
    }

    /**
     * Refuse an order change that a Conditional account's wallet cannot cover
     * (D67). Only a change that raises what must be covered is checked: an
     * edit that takes items away or lowers the price never fails for a wallet
     * that has since run down. Orders paid online through Banij's gateway are
     * not checked, as at placement.
     *
     * @throws OrderRevisionRefused
     */
    public function assertCanAmend(BusinessAccount $account, Order $order, Money $before, Money $after): void
    {
        if (! $this->requiresWalletCover($account) || ! $order->isCashOnDelivery() || ! $after->greaterThan($before)) {
            return;
        }

        if (WalletPaymentMethod::canCover($account, $after)) {
            return;
        }

        $available = WalletPaymentMethod::spendable($account, $after) ?? Money::zero($after->currency);

        throw OrderRevisionRefused::walletCover($after, $available);
    }
}
