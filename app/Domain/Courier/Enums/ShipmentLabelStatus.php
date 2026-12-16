<?php

namespace App\Domain\Courier\Enums;

use App\Domain\Courier\Models\Shipment;
use App\Domain\Courier\Models\ShipmentLabel;
use App\Domain\Courier\Queries\CourierBookability;
use App\Domain\Order\Enums\OrderCourierStatus;

/**
 * Where a parcel's shipping label stands, as staff and the Partner see it.
 *
 * Derived, never stored: from the shipment's current label version and the
 * reason, if any, one could not be issued.
 */
enum ShipmentLabelStatus: string
{
    /** A parcel that needs none, cancelled, or not attempted yet. */
    case NotAvailable = 'not_available';

    /** Something must arrive or be fixed first: the courier's references, the recipient, the warehouse. */
    case NeedsInformation = 'needs_information';

    /** The first version is issued and printable. */
    case Ready = 'ready';

    /** A corrected version replaced the first; it is the one printed. */
    case Corrected = 'corrected';

    public static function of(Shipment $shipment, ?ShipmentLabel $current): self
    {
        if ($current !== null) {
            return $current->version > 1 ? self::Corrected : self::Ready;
        }

        // Every parcel that goes out by courier gets a label, so one that could
        // not be made says what it is waiting for.
        if ($shipment->status === OrderCourierStatus::Cancelled || ! CourierBookability::ships($shipment->order)) {
            return self::NotAvailable;
        }

        return $shipment->label_blocker !== null ? self::NeedsInformation : self::NotAvailable;
    }

    public function label(): string
    {
        return __("shipping_label.status.{$this->value}");
    }

    public function tone(): string
    {
        return match ($this) {
            self::Ready => 'success',
            self::Corrected => 'info',
            self::NeedsInformation => 'warning',
            self::NotAvailable => 'neutral',
        };
    }

    public function isPrintable(): bool
    {
        return $this === self::Ready || $this === self::Corrected;
    }
}
