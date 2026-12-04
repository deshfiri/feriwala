<?php

namespace App\Domain\Courier\Queries;

use App\Domain\Courier\Enums\ShipmentLabelSize;
use App\Domain\Courier\Models\ShipmentLabel;
use App\Domain\Courier\ShipmentLabelLogos;
use App\Domain\Settings\PrintBrand;
use App\Support\Barcode\Code128;
use App\Support\Barcode\QrCode;
use Carbon\CarbonImmutable;

/**
 * One frozen label version, laid out for one label size -- what the print view
 * renders, and nothing it may not.
 *
 * Read only from the label's own columns: nothing here looks at the live
 * Storefront, order, customer or warehouse, so a reprint shows exactly what was
 * issued. The one value that is not frozen is when it was printed. Text arrives
 * unescaped and is escaped by the view; the barcode and QR code are geometry
 * only, both encoding the courier's own identifier.
 */
class ShipmentLabelDocument
{
    public function __construct(
        protected ShipmentLabelLogos $logos,
        protected PrintBrand $brand,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(ShipmentLabel $label, ShipmentLabelSize $size, ?CarbonImmutable $printedAt = null): array
    {
        [$address, $area] = $this->addressParts($label->delivery_address);
        $addressLength = mb_strlen($address.' '.$area);
        $barcode = $this->barcodeValue($label);

        return [
            'id' => $label->public_id,
            'version' => $label->version,
            'detailed' => $size->isDetailed(),

            'store' => [
                'name' => $label->store_name,
                // A long name is set smaller rather than cut short.
                'long_name' => mb_strlen($label->store_name) > 28,
                'logo' => $this->logos->dataUri($label),
            ],
            // A wholesale order's label is Banij's own; a shop's ends "Managed by" Banij's logo.
            'banij_branded' => $label->isBanijBranded(),
            'managed_by_logo' => $label->isBanijBranded() ? null : $this->brand->banijLogo(),
            'parcel' => __('shipping_label.parcel_of', ['number' => $label->parcel_number, 'count' => $label->parcel_count]),

            'courier' => $label->courier_provider_name,
            // The courier's own logo in place of its name; the name stands in without one.
            'courier_logo' => $this->brand->courierLogo($label->courier_provider_code),
            'consignment_id' => $label->consignment_id,
            'tracking_code' => $label->tracking_code,
            // Each courier numbers a parcel its own way: one box when it has one number.
            'ids' => $this->ids($label),
            // The barcode carries the consignment id; the tracking id where there is none.
            'barcode_value' => $barcode,
            'barcode_svg' => Code128::svg($barcode, ShipmentLabelSnapshot::BARCODE_MAX_WIDTH, $size->barcodeHeightInches()),
            // The QR code carries the order id, for Banij's own scan station.
            'qr_value' => $label->order_reference,
            'qr_svg' => QrCode::svg($label->order_reference, $size->qrMaxInches()),
            'qr_min_inches' => sprintf('%.4F', QrCode::inchesAt($label->order_reference, QrCode::MIN_MODULE_DOTS)),

            'order_reference' => $label->order_reference,
            'storefront_reference' => $label->storefront_order_reference,
            'delivery_type' => __('shipping_label.delivery_home'),
            'weight' => $this->weight($label->parcel_weight_kg),

            'recipient' => [
                'name' => $label->recipient_name,
                'phone' => $label->recipient_phone,
                'address' => $address,
                'area' => $area,
            ],
            // Long addresses start a step or two smaller; the page steps further
            // once the fonts are in. An address is never cut short.
            'fit' => $this->fit($addressLength, $size),
            'instructions' => $label->delivery_instructions,

            'items' => $this->items($label, $size),

            'payment' => $label->is_prepaid
                ? ['prepaid' => true, 'caption' => __('shipping_label.prepaid'), 'amount' => __('shipping_label.nothing_due', ['amount' => $label->cod_amount->format()])]
                : ['prepaid' => false, 'caption' => __('shipping_label.cash_on_delivery'), 'amount' => $label->cod_amount->format()],

            'warehouse' => [
                'name' => $label->warehouse_name,
                'contact' => $label->warehouse_contact_name,
                'phone' => $label->warehouse_phone,
                'address' => implode(', ', array_filter([
                    $label->warehouse_return_address['line'] ?? null,
                    $label->warehouse_return_address['area'] ?? null,
                    trim(($label->warehouse_return_address['district'] ?? '').' '.($label->warehouse_return_address['postcode'] ?? '')),
                ])),
            ],

            'printed_at' => ($printedAt ?? CarbonImmutable::now())->timezone(config('app.timezone'))->format('d/m/y g:ia'),
        ];
    }

    /**
     * The consignment id when it can be drawn at the label's width, else what
     * was frozen when the label was issued (the courier's tracking id).
     */
    protected function barcodeValue(ShipmentLabel $label): string
    {
        $consignment = $label->consignment_id;

        if ($consignment !== null && $consignment !== ''
            && Code128::canEncode($consignment)
            && Code128::moduleDots($consignment, ShipmentLabelSnapshot::BARCODE_MAX_WIDTH) !== null) {
            return $consignment;
        }

        return $label->barcode_value;
    }

    /**
     * The courier's numbers for this parcel, as boxes: two when it has a
     * tracking id and a different consignment id (Steadfast), one when they
     * are the same number (Pathao, Carrybee) or there is only one (RedX).
     *
     * @return list<array{caption: string, value: string, field: string}>
     */
    protected function ids(ShipmentLabel $label): array
    {
        $tracking = $label->tracking_code !== null && $label->tracking_code !== '' ? $label->tracking_code : null;
        $consignment = $label->consignment_id !== null && $label->consignment_id !== '' ? $label->consignment_id : null;

        if ($tracking !== null && $consignment !== null && $tracking !== $consignment) {
            return [
                ['caption' => __('shipping_label.consignment_id'), 'value' => $consignment, 'field' => 'consignment'],
                ['caption' => __('shipping_label.tracking_id'), 'value' => $tracking, 'field' => 'tracking'],
            ];
        }

        if ($tracking !== null && $consignment !== null) {
            return [['caption' => __('shipping_label.consignment_tracking_id'), 'value' => $consignment, 'field' => 'consignment']];
        }

        return $consignment !== null
            ? [['caption' => __('shipping_label.consignment_id'), 'value' => $consignment, 'field' => 'consignment']]
            : [['caption' => __('shipping_label.tracking_id'), 'value' => (string) $tracking, 'field' => 'tracking']];
    }

    /**
     * The delivery address as printed, in two parts: the street-level address
     * (lines, landmark, area or union), then the administrative area (upazila,
     * city, district with postcode, division) -- with nothing said twice.
     *
     * @param  array<string, string|null>  $address
     * @return array{0: string, 1: string}
     */
    protected function addressParts(array $address): array
    {
        $street = array_values(array_unique(array_filter([
            $address['line1'] ?? null,
            $address['line2'] ?? null,
            $address['landmark'] ?? null,
            $address['area'] ?? null,
        ])));

        $districtName = $address['district'] ?? null;
        // A city or division that is also the district is said once, with the district.
        $sameAsDistrict = fn (?string $part): ?string => $part !== null && $part === $districtName ? null : $part;

        $area = array_filter([
            $address['upazila'] ?? null,
            $sameAsDistrict($address['city'] ?? null),
            trim(($districtName ?? '').' '.($address['postcode'] ?? '')),
            $sameAsDistrict($address['division'] ?? null),
        ]);

        // A part the street address already names is not repeated.
        $area = array_values(array_unique(array_diff($area, $street)));

        return [implode(', ', $street), implode(', ', $area)];
    }

    /**
     * What is in the parcel, by product code only -- never a product's title:
     * "FW-1001 ×2 + FW-1002", then "+3 more" past the size's limit. A one-code
     * summary is there too, for when the label needs the room. Labels issued
     * before codes were frozen show the count only.
     *
     * @return array{codes: list<string>, more: int, summary: list<string>, summary_more: int, count: int, units: int|null}
     */
    protected function items(ShipmentLabel $label, ShipmentLabelSize $size): array
    {
        $codes = [];

        foreach ($label->items ?? [] as $item) {
            $sku = trim($item['sku']);

            if ($sku === '') {
                continue;
            }

            $quantity = $item['quantity'];
            $codes[] = $quantity > 1 ? __('shipping_label.code_line', ['code' => $sku, 'quantity' => $quantity]) : $sku;
        }

        $count = count($label->items ?? []);

        return [
            'codes' => array_slice($codes, 0, $size->itemLines()),
            'more' => max(0, $count - min(count($codes), $size->itemLines())),
            'summary' => array_slice($codes, 0, 1),
            'summary_more' => max(0, $count - min(count($codes), 1)),
            'count' => $count,
            'units' => $label->item_quantity,
        ];
    }

    /**
     * "1.04 kg" from the frozen decimal string; never converted through a float.
     */
    protected function weight(?string $kilograms): ?string
    {
        if ($kilograms === null) {
            return null;
        }

        $trimmed = str_contains($kilograms, '.') ? rtrim(rtrim($kilograms, '0'), '.') : $kilograms;

        return __('shipping_label.weight_kg', ['weight' => $trimmed]);
    }

    /**
     * The fitting level a label starts at, from its address length alone. The
     * print page raises it further, one level at a time, if the rendered text
     * still does not fit.
     */
    protected function fit(int $length, ShipmentLabelSize $size): int
    {
        [$tight, $tighter] = $size->isDetailed() ? [150, 230] : [80, 130];

        return match (true) {
            $length > $tighter => 2,
            $length > $tight => 1,
            default => 0,
        };
    }
}
