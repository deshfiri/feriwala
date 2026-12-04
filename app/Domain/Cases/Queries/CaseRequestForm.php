<?php

namespace App\Domain\Cases\Queries;

use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;

/**
 * What the return and exchange request form needs, the same for a Partner
 * asking on their own order and for staff opening a case on a Partner's
 * behalf (D35): the products a replacement can be, and the lines asked for.
 */
class CaseRequestForm
{
    /**
     * The products a store sells, for choosing a replacement that is not the same one.
     *
     * @return list<array{sku: string, label: string}>
     */
    public function replacementChoices(Website $website): array
    {
        return array_values(WebsiteProduct::query()
            ->where('website_id', $website->id)
            ->where('status', WebsiteProductStatus::Published->value)
            ->whereHas('product')
            ->with('product:id,name,sku')
            ->limit(100)
            ->get()
            ->map(fn (WebsiteProduct $selection) => ['sku' => $selection->product->sku, 'label' => $selection->product->name])
            ->sortBy('label')
            ->values()
            ->all());
    }

    /**
     * Quantities by SKU, with nothing asked for dropped.
     *
     * @param  array<string, mixed>  $lines
     * @return array<string, int>
     */
    public function quantities(array $lines): array
    {
        $quantities = [];

        foreach ($lines as $sku => $quantity) {
            if ((int) $quantity > 0) {
                $quantities[(string) $sku] = (int) $quantity;
            }
        }

        return $quantities;
    }

    /**
     * The chosen replacements, with the empty choices dropped.
     *
     * @param  array<array-key, mixed>|null  $replacements
     * @return array<string, string>
     */
    public function replacements(?array $replacements): array
    {
        return array_filter($replacements ?? [], fn ($sku) => is_string($sku) && $sku !== '');
    }
}
