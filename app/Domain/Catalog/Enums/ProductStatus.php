<?php

namespace App\Domain\Catalog\Enums;

use App\Support\StateMachine\TransitionableState;
use App\Support\Status\HasTranslatedLabel;

/**
 * Every product status §11.2 names, with the moves each allows.
 *
 * §11.2 lists eleven statuses, but they answer three different questions, and
 * one column cannot hold all three answers at once: a product is Active **and**
 * Partner Selling Enabled **and** Wholesale Disabled simultaneously. So the eleven
 * are one vocabulary on three axes:
 *
 *   - **lifecycle** — Draft, Pending Review, Active, Inactive, Out of Stock,
 *     Discontinued, Archived — held in `products.status`;
 *   - **Partner Selling** — Enabled or Disabled;
 *   - **wholesale** — Enabled or Disabled.
 *
 * A state only ever moves to another state on its own axis, and each axis lives
 * in its own column (the channel columns arrive with P3-10). Declaring all eleven
 * here keeps §11.2's list in one place, where a twelfth added by somebody later
 * has to say which axis it belongs to.
 */
enum ProductStatus: string implements TransitionableState
{
    use HasTranslatedLabel;

    case Draft = 'draft';
    case PendingReview = 'pending_review';
    case Active = 'active';
    case Inactive = 'inactive';
    case OutOfStock = 'out_of_stock';
    case Discontinued = 'discontinued';
    case Archived = 'archived';

    case PartnerSellingEnabled = 'partner_selling_enabled';
    case PartnerSellingDisabled = 'partner_selling_disabled';

    case WholesaleEnabled = 'wholesale_enabled';
    case WholesaleDisabled = 'wholesale_disabled';

    public const AXIS_LIFECYCLE = 'lifecycle';

    public const AXIS_PARTNER_SELLING = 'partner_selling';

    public const AXIS_WHOLESALE = 'wholesale';

    /**
     * @return array<int, self>
     */
    public function transitionsTo(): array
    {
        return match ($this) {
            // Nothing reaches a partner without somebody who may publish
            // deciding it. Someone holding that permission is the reviewer, so
            // they go straight to Active; Pending Review remains for an author
            // who cannot publish to hand it on.
            self::Draft => [self::PendingReview, self::Active, self::Archived],

            // Review ends in approval or a return to the author.
            self::PendingReview => [self::Draft, self::Active, self::Archived],

            self::Active => [self::Inactive, self::OutOfStock, self::Discontinued, self::Archived],
            self::Inactive => [self::Active, self::Discontinued, self::Archived],

            // Set by hand today; the inventory tasks (P3.C) will drive it.
            self::OutOfStock => [self::Active, self::Inactive, self::Discontinued, self::Archived],

            // No longer made or sourced. It can be retired, not revived: a
            // product that comes back is a decision to review again.
            self::Discontinued => [self::Archived],

            /*
             * The retired record. It never returns straight to sale — only to
             * Draft, which means it passes review again before any partner can
             * offer it.
             */
            self::Archived => [self::Draft],

            self::PartnerSellingEnabled => [self::PartnerSellingDisabled],
            self::PartnerSellingDisabled => [self::PartnerSellingEnabled],

            self::WholesaleEnabled => [self::WholesaleDisabled],
            self::WholesaleDisabled => [self::WholesaleEnabled],
        };
    }

    public function isTerminal(): bool
    {
        return $this->transitionsTo() === [];
    }

    public function axis(): string
    {
        return match ($this) {
            self::PartnerSellingEnabled, self::PartnerSellingDisabled => self::AXIS_PARTNER_SELLING,
            self::WholesaleEnabled, self::WholesaleDisabled => self::AXIS_WHOLESALE,
            default => self::AXIS_LIFECYCLE,
        };
    }

    /**
     * The statuses `products.status` may hold.
     *
     * @return array<int, self>
     */
    public static function lifecycle(): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $status) => $status->axis() === self::AXIS_LIFECYCLE,
        ));
    }

    /**
     * Whether moving here needs a written reason.
     *
     * Retiring a product is the move somebody will later ask about — "why can
     * we not sell this any more" — and the answer should be on the record.
     */
    public function requiresReason(): bool
    {
        return in_array($this, [self::Discontinued, self::Archived], true);
    }

    /**
     * Whether a product in this status may be offered to anybody at all.
     */
    public function isSellable(): bool
    {
        return $this === self::Active;
    }

    protected static function statusLabelGroup(): string
    {
        return 'product';
    }

    public function tone(): string
    {
        return match ($this) {
            self::Active, self::PartnerSellingEnabled, self::WholesaleEnabled => 'success',
            self::PendingReview => 'info',
            self::OutOfStock, self::Inactive => 'warning',
            self::Discontinued => 'danger',
            self::Draft, self::Archived, self::PartnerSellingDisabled, self::WholesaleDisabled => 'neutral',
        };
    }
}
