<?php

namespace App\Domain\Order;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Catalog\Enums\SalesChannel;
use App\Domain\Catalog\ProductEligibility;
use App\Domain\Order\Actions\PlaceOrderOnBehalf;
use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Enums\WebsiteStatusChangeSource;
use App\Domain\Website\Models\Website;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What a Partner's manual orders go through when they have no storefront: the
 * business itself, under its registered name (D144).
 *
 * An order, its customer and its payment each belong to a store, so the business
 * has one row beside the websites for exactly this. It is **not a website**: it
 * has no address, no products, no coupons and no charges, takes no place in the
 * package's website or product limits, and {@see Website} leaves it out of every
 * query about websites. It is written the first time an order needs it, never
 * for having looked at the form.
 */
class ManualSalesChannel
{
    /** What the New order form sends in place of a storefront's id. */
    public const string VALUE = 'business';

    private const int NAME_LENGTH = 120;

    public function __construct(
        protected ProductEligibility $eligibility,
    ) {}

    /**
     * Whether the account's package lets it sell to customers at all: without
     * Partner Selling there is no product it could put on such an order.
     */
    public function allowedFor(BusinessAccount $account): bool
    {
        return $this->eligibility->allowsChannel($account, SalesChannel::PartnerSelling);
    }

    /**
     * The channel to show and price an order on. Not written when the business
     * has not used it yet: only placing an order does that ({@see open()}).
     */
    public function for(BusinessAccount $account): Website
    {
        $channel = $this->existing($account) ?? new Website([
            'business_account_id' => $account->id,
            'status' => WebsiteStatus::Active,
            'currency_code' => Currency::base()->value,
            'payment_config' => [],
            'shipping_config' => [],
            'is_manual_channel' => true,
        ]);

        // Always the business's name as it is today, not as it was then.
        $channel->name = $this->nameOf($account);

        return $channel->setRelation('businessAccount', $account);
    }

    /**
     * The channel as a stored row, for an order to be placed on. Two first
     * orders at once share the one row.
     *
     * @see PlaceOrderOnBehalf
     */
    public function open(BusinessAccount $account, User $actor): Website
    {
        return DB::transaction(function () use ($account, $actor): Website {
            BusinessAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();

            $channel = $this->for($account);

            if ($channel->exists) {
                $channel->save();

                return $channel;
            }

            $label = 'manual-'.Str::lower((string) Str::ulid());

            $channel->forceFill([
                'slug' => $label,
                'subdomain' => $label,
                'activated_at' => CarbonImmutable::now(),
                'created_by' => $actor->id,
            ])->save();

            $channel->recordStatusChange(
                null,
                WebsiteStatus::Active,
                new StatusChange(actorId: $actor->id),
                ['source' => WebsiteStatusChangeSource::System->value],
            );

            // With the columns the database fills in itself.
            return $channel->refresh()->setRelation('businessAccount', $account);
        });
    }

    protected function existing(BusinessAccount $account): ?Website
    {
        /** @var Website|null $channel */
        $channel = Website::query()
            ->withManualChannel()
            ->where('business_account_id', $account->id)
            ->where('is_manual_channel', true)
            ->first();

        return $channel;
    }

    protected function nameOf(BusinessAccount $account): string
    {
        return mb_substr($account->name, 0, self::NAME_LENGTH);
    }
}
