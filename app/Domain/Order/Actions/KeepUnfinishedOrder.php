<?php

namespace App\Domain\Order\Actions;

use App\Domain\Order\Data\WebsiteOrderLine;
use App\Domain\Order\Enums\UnfinishedOrderStatus;
use App\Domain\Order\Exceptions\WebsiteOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\UnfinishedOrder;
use App\Domain\Order\Queries\PriceWebsiteOrder;
use App\Domain\Website\Models\Website;
use App\Support\Localization\MobileNumber;
use Illuminate\Support\Facades\DB;

/**
 * Keep what a shopper has typed at the checkout so far (D98), as the storefront
 * passes it on. The same basket again is the same row, with what is new filled
 * in: a name typed earlier is never lost to an empty box later.
 *
 * What the goods come to is Banij's own price, not the storefront's word.
 */
class KeepUnfinishedOrder
{
    /** What was typed just before the order may still arrive just after it. */
    private const LATE_MINUTES = 2;

    public function __construct(protected PriceWebsiteOrder $pricing, protected MobileNumber $mobiles) {}

    /**
     * @param  array{reference: string, mobile: string, name: string|null, email: string|null, address: array<string, string>, items: list<array{sku: string, quantity: int}>, resume_url: string|null, language: string|null}  $typed
     *
     * @throws WebsiteOrderRefused when the shop does not sell these goods now
     */
    public function handle(Website $website, array $typed): ?UnfinishedOrder
    {
        if (! $website->keeps_unfinished_orders || $this->orderedJustNow($website, $typed['mobile'])) {
            return null;
        }

        $quote = $this->pricing->quote($website, $typed['items']);

        return DB::transaction(function () use ($website, $typed, $quote): ?UnfinishedOrder {
            /** @var UnfinishedOrder|null $kept */
            $kept = UnfinishedOrder::query()->where('website_id', $website->id)->where('reference', $typed['reference'])->lockForUpdate()->first();

            // Placed already: this only arrived late.
            if ($kept?->status === UnfinishedOrderStatus::Ordered) {
                return null;
            }

            $address = array_filter($typed['address'], fn (string $value) => $value !== '');

            $row = UnfinishedOrder::query()->updateOrCreate(
                ['website_id' => $website->id, 'reference' => $typed['reference']],
                [
                    'business_account_id' => $website->business_account_id,
                    'mobile' => $typed['mobile'],
                    'name' => $typed['name'] ?? $kept?->name,
                    'email' => $typed['email'] ?? $kept?->email,
                    'shipping_address' => $address === [] ? $kept?->shipping_address : $address,
                    'items' => array_values(array_map(fn (WebsiteOrderLine $line): array => [
                        'sku' => $line->sku,
                        'label' => $this->label($line),
                        'quantity' => $line->quantity,
                    ], $quote->lines)),
                    'goods_total' => $quote->subtotal,
                    'currency_code' => $quote->currency->value,
                    'resume_url' => $typed['resume_url'] ?? $kept?->resume_url,
                    'language' => $typed['language'] ?? $kept?->language,
                    'last_seen_at' => now(),
                ],
            );

            // One person once: an older basket of theirs nobody has followed up is out of date.
            UnfinishedOrder::query()
                ->where('website_id', $website->id)->where('mobile', $typed['mobile'])->whereKeyNot($row->id)
                ->where('status', UnfinishedOrderStatus::Waiting->value)->where('sms_count', 0)
                ->delete();

            return $row->refresh();
        });
    }

    protected function orderedJustNow(Website $website, string $mobile): bool
    {
        return Order::query()
            ->where('website_id', $website->id)
            ->where('created_at', '>=', now()->subMinutes(self::LATE_MINUTES))
            ->get(['id', 'customer'])
            ->contains(fn (Order $order): bool => $this->mobiles->normalise((string) ($order->customer['mobile'] ?? ($order->customer['phone'] ?? ''))) === $mobile);
    }

    protected function label(WebsiteOrderLine $line): string
    {
        $line->variant?->loadMissing('values');
        $kind = $line->variant?->values->pluck('value')->implode(' / ') ?? '';

        return $kind === '' ? $line->product->name : $line->product->name.' — '.$kind;
    }
}
