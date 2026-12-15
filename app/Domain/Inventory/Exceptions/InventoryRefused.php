<?php

namespace App\Domain\Inventory\Exceptions;

use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockReservationStatus;
use RuntimeException;

/**
 * An inventory change the rules do not allow, refused before anything is written.
 *
 * A refusal is an answer to what was asked — "that warehouse is switched off",
 * "there are not that many available" — so each carries the message a person is
 * shown, in their language.
 */
class InventoryRefused extends RuntimeException
{
    /** A cancelled purchase whose units are no longer all on the shelf. */
    public static function purchaseInUse(): self
    {
        return new self(__('inventory.refused.purchase_in_use'));
    }

    /**
     * A warehouse holds fewer of a Partner's free units than staff asked to move
     * out of it. Read under the stock row's lock.
     */
    public static function partnerStockShort(int $free, int $requested): self
    {
        return new self(__('inventory.refused.partner_stock_short', ['free' => $free, 'requested' => $requested]));
    }

    /** Units cannot be moved to the warehouse they are already in. */
    public static function sameWarehouse(): self
    {
        return new self(__('inventory.refused.same_warehouse'));
    }

    public static function warehouseInactive(): self
    {
        return new self(__('inventory.refused.warehouse_inactive'));
    }

    public static function defaultMustStayActive(): self
    {
        return new self(__('inventory.refused.default_must_stay_active'));
    }

    public static function defaultMustBeActive(): self
    {
        return new self(__('inventory.refused.default_must_be_active'));
    }

    public static function chooseVariation(): self
    {
        return new self(__('inventory.refused.choose_variation'));
    }

    public static function variationNotOfProduct(): self
    {
        return new self(__('inventory.refused.variation_not_of_product'));
    }

    public static function alreadyTracked(): self
    {
        return new self(__('inventory.refused.already_tracked'));
    }

    /**
     * A stock row that has a history is part of the ledger and stays; only one
     * that was never used can be removed.
     */
    public static function stockHasHistory(): self
    {
        return new self(__('inventory.refused.stock_has_history'));
    }

    /**
     * No active warehouse holds the whole quantity of a SKU (§19: out-of-stock
     * protection). A reservation is never split, and never oversells.
     */
    public static function outOfStock(string $sku, int $requested, int $available): self
    {
        return new self(__('inventory.refused.out_of_stock', [
            'sku' => $sku,
            'requested' => $requested,
            'available' => $available,
        ]));
    }

    public static function notYetExpired(): self
    {
        return new self(__('inventory.refused.not_yet_expired'));
    }

    public static function reservationEnded(StockReservationStatus $status): self
    {
        return new self(__('inventory.refused.reservation_ended', [
            'status' => __('inventory.reservation_statuses.'.$status->value),
        ]));
    }

    /**
     * A reference already reserved something different. A retry must be the same
     * request; anything else is a second order borrowing the first one's name.
     */
    public static function referenceInUse(string $reference): self
    {
        return new self(__('inventory.refused.reference_in_use', ['reference' => $reference]));
    }

    /**
     * Stock is only set aside for an account that can trade: allocating to one
     * that cannot would take units away from everyone for nobody (P3-30).
     */
    public static function accountCannotHoldStock(string $account): self
    {
        return new self(__('inventory.refused.account_cannot_hold_stock', ['account' => $account]));
    }

    /**
     * An account's allocation holds fewer units than were asked of it. Read under
     * the item's row lock, so the figure is the true one (P3-30).
     */
    public static function allocationInsufficient(int $held, int $requested): self
    {
        return new self(__('inventory.refused.allocation_insufficient', [
            'held' => $held,
            'requested' => $requested,
        ]));
    }

    /**
     * A bucket holds fewer units than were asked of it (§19: overselling
     * prevention). Read under the row lock, so the figure is the true one.
     */
    public static function insufficient(StockBucket $bucket, int $held, int $requested): self
    {
        return new self(__('inventory.refused.insufficient', [
            'bucket' => __('inventory.buckets.'.$bucket->value),
            'held' => $held,
            'requested' => $requested,
        ]));
    }
}
