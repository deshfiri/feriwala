<?php

namespace App\Domain\Website\Queries;

use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Models\Order;
use App\Domain\Website\Models\WebsiteCustomer;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Database\Eloquent\Builder;

/**
 * The orders that belong to a website customer's account (D53), on that website
 * only — never another partner's shop, whatever number or email they share.
 *
 *   - the orders placed while signed in to the account (its storefront
 *     reference on the order);
 *   - once their mobile is verified, every order on the website placed with
 *     that number (the customer record the number keys);
 *   - once their email is verified, every order on the website placed with
 *     that email, under any number.
 *
 * Nothing is moved: an order stays on the customer record it was placed under,
 * and the account reads across them. A verified number or email is what lets
 * an earlier guest order in — knowing one is not enough.
 *
 * The shop's owner, looking at their own customer, sees every order of that
 * customer record whether or not the number was verified ({@see self::forOwner()}).
 */
class CustomerAccountOrders
{
    /**
     * @return Builder<Order>
     */
    public function forAccount(WebsiteCustomer $customer): Builder
    {
        return $this->query($customer, $customer->mobile_verified_at !== null);
    }

    /**
     * What the website's owner sees of their customer: all of that customer
     * record's orders, and those under a proven email.
     *
     * @return Builder<Order>
     */
    public function forOwner(WebsiteCustomer $customer): Builder
    {
        return $this->query($customer, true);
    }

    /**
     * Orders that count towards what the customer spent: everything but the
     * cancelled and the returned.
     *
     * @param  Builder<Order>  $orders
     */
    public function spent(Builder $orders, string $currency = 'BDT'): Money
    {
        $sum = (clone $orders)
            ->whereNotIn('stage', [OrderStage::Cancelled->value, OrderStage::Returned->value])
            ->reorder()
            ->sum('total');

        return Money::fromDecimal(number_format((float) $sum, 2, '.', ''), Currency::from($currency));
    }

    /**
     * @return Builder<Order>
     */
    protected function query(WebsiteCustomer $customer, bool $includeRecord): Builder
    {
        $reference = $customer->storefront_customer_reference;
        $email = $customer->email_verified_at !== null ? $customer->email_normalized : null;

        return Order::query()
            ->where('source', OrderSource::Website->value)
            ->where('website_id', $customer->website_id)
            ->where(function (Builder $query) use ($customer, $reference, $email, $includeRecord): void {
                // Placed while signed in to this account, under whatever number
                // was typed at checkout. The reference is unique on the website.
                if ($reference !== null) {
                    $query->where(fn (Builder $signedIn) => $signedIn
                        ->where('customer->storefront_customer_reference', $reference)
                        ->where('customer->is_guest', false));
                } else {
                    $query->whereRaw('false');
                }

                if ($includeRecord) {
                    $query->orWhere('website_customer_id', $customer->id);
                }

                if ($email !== null) {
                    $query->orWhereIn('website_customer_id', WebsiteCustomer::query()
                        ->select('id')
                        ->where('website_id', $customer->website_id)
                        ->where('email_normalized', $email));
                }
            })
            ->orderByDesc('placed_at')
            ->orderByDesc('id');
    }
}
