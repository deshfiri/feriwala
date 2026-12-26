<?php

namespace App\Domain\SupportTicket\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Models\Payment;
use App\Domain\Catalog\Models\Product;
use App\Domain\Order\Models\Order;
use App\Domain\Website\Models\Website;

/**
 * The records a partner may point a ticket at, always resolved inside their
 * own business account. An order, website or payment of another account is
 * simply not found; nothing the browser sends is trusted as a scope.
 */
class SupportRelatedRecords
{
    public const OPTION_LIMIT = 50;

    /**
     * Recent choices for the create form, per kind.
     *
     * @return array<string, list<array{value: string, label: string}>>
     */
    public function options(BusinessAccount $account): array
    {
        return [
            'order' => array_values(Order::query()
                ->where('business_account_id', $account->id)
                ->latest('id')
                ->limit(self::OPTION_LIMIT)
                ->get(['id', 'public_id', 'reference'])
                ->map(fn (Order $order) => ['value' => $order->public_id, 'label' => (string) $order->reference])
                ->all()),
            'website' => $this->websites($account),
            'payment' => array_values(Payment::query()
                ->where('business_account_id', $account->id)
                ->latest('id')
                ->limit(self::OPTION_LIMIT)
                ->get(['id', 'public_id', 'reference'])
                ->map(fn (Payment $payment) => ['value' => $payment->public_id, 'label' => (string) $payment->reference])
                ->all()),
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function websites(BusinessAccount $account): array
    {
        return array_values(Website::query()
            ->where('business_account_id', $account->id)
            ->orderBy('name')
            ->get(['id', 'public_id', 'name'])
            ->map(fn (Website $website) => ['value' => $website->public_id, 'label' => (string) $website->name])
            ->all());
    }

    /**
     * The record as `[id, label]`, or null when it is not this account's to name.
     * A product is the central catalogue's, found by its BPC (SKU).
     *
     * @return array{id: string, label: string}|null
     */
    public function resolve(BusinessAccount $account, string $kind, string $identifier): ?array
    {
        $identifier = trim($identifier);

        if ($identifier === '') {
            return null;
        }

        return match ($kind) {
            'order' => ($order = Order::query()->where('business_account_id', $account->id)
                ->where(fn ($q) => $q->where('public_id', $identifier)->orWhere('reference', $identifier))
                ->first()) === null ? null : ['id' => $order->public_id, 'label' => (string) $order->reference],
            'payment' => ($payment = Payment::query()->where('business_account_id', $account->id)
                ->where(fn ($q) => $q->where('public_id', $identifier)->orWhere('reference', $identifier))
                ->first()) === null ? null : ['id' => $payment->public_id, 'label' => (string) $payment->reference],
            'website' => ($website = Website::query()->where('business_account_id', $account->id)
                ->where('public_id', $identifier)
                ->first()) === null ? null : ['id' => $website->public_id, 'label' => (string) $website->name],
            'product' => $this->product($identifier),
            default => null,
        };
    }

    /**
     * A product of the central catalogue by its BPC (SKU) or id: the one kind a
     * vendor's ticket may point at (D137).
     *
     * @return array{id: string, label: string}|null
     */
    public function product(string $identifier): ?array
    {
        $identifier = trim($identifier);

        if ($identifier === '') {
            return null;
        }

        $product = Product::query()
            ->where(fn ($q) => $q->where('sku', $identifier)->orWhere('public_id', $identifier))
            ->first();

        return $product === null ? null : ['id' => $product->public_id, 'label' => trim($product->name.' ('.$product->sku.')')];
    }
}
