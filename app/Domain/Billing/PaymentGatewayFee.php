<?php

namespace App\Domain\Billing;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Website\Models\Website;
use App\Models\User;
use App\Support\Money\Money;
use InvalidArgumentException;
use Throwable;

/**
 * The payment gateway fee (D54): what Banij's payment gateway costs, charged
 * as a percentage of what is paid through it.
 *
 *  - **Storefront orders paid online** carry it instead of the cash-on-delivery
 *    charge. Each Partner decides, per storefront, who covers it: by default
 *    the Partner (taken from the order's settlement), or the customer (added
 *    to what they pay, shown as part of the total, never as its own line).
 *  - **Banij Hub balance top-ups**: Banij's administrator decides who covers
 *    it: by default the Partner (added on top of the requested amount; the
 *    requested amount is credited), or Banij, as a benefit.
 *
 * One percentage for both, set in Admin → Settings → Payments, default 3%.
 * The rate and who pays are frozen on each order and top-up when it is made,
 * so a later change never rewrites what was already agreed.
 */
class PaymentGatewayFee
{
    public const PERCENT = 'payment.gateway_fee_percent';

    public const TOPUP_PARTNER_PAYS = 'payment.topup_gateway_fee_partner_pays';

    public const DEFAULT_PERCENT = '3.00';

    /** The highest rate an administrator may set. */
    public const MAX_PERCENT = '20';

    /** Who covers a storefront order's fee, frozen on the order. */
    public const PAYER_PARTNER = 'partner';

    public const PAYER_CUSTOMER = 'customer';

    public function __construct(
        protected SettingsRepository $settings,
        protected RecordAuditLog $audit,
    ) {}

    /** The rate, in percent, as an exact decimal string ("3.00"). */
    public function percent(): string
    {
        try {
            $value = $this->settings->get(self::PERCENT);
        } catch (Throwable) {
            $value = null;
        }

        return is_string($value) && is_numeric($value) && bccomp($value, '0', 2) >= 0
            ? bcadd($value, '0', 2)
            : self::DEFAULT_PERCENT;
    }

    /** Whether a Partner pays the fee on a top-up (true by default) or Banij does. */
    public function topUpPartnerPays(): bool
    {
        try {
            $value = $this->settings->get(self::TOPUP_PARTNER_PAYS);
        } catch (Throwable) {
            $value = null;
        }

        return $value === null ? true : (bool) $value;
    }

    /** The fee on an amount at the current rate, rounded to the paisa. */
    public function on(Money $amount, ?string $percent = null): Money
    {
        return $amount->percentage($percent ?? $this->percent());
    }

    /**
     * Worked examples at the current rate, for the screens that explain the
     * fee: a ৳1,000 storefront order and a ৳10,000 top-up, each both ways.
     * Every figure is worked out here; the screens only show them (§36.1).
     *
     * @return array{order: array{amount: array<string, mixed>, fee: array<string, mixed>, partner_pays: array{customer: array<string, mixed>, partner: array<string, mixed>}, customer_pays: array{customer: array<string, mixed>, partner: array<string, mixed>}}, topup: array{amount: array<string, mixed>, fee: array<string, mixed>, partner_pays: array<string, mixed>}}
     */
    public function examples(): array
    {
        $order = Money::fromDecimal('1000.00');
        $orderFee = $this->on($order);
        $topUp = Money::fromDecimal('10000.00');
        $topUpFee = $this->on($topUp);

        return [
            'order' => [
                'amount' => $order->jsonSerialize(),
                'fee' => $orderFee->jsonSerialize(),
                'partner_pays' => ['customer' => $order->jsonSerialize(), 'partner' => $order->minus($orderFee)->jsonSerialize()],
                'customer_pays' => ['customer' => $order->plus($orderFee)->jsonSerialize(), 'partner' => $order->jsonSerialize()],
            ],
            'topup' => [
                'amount' => $topUp->jsonSerialize(),
                'fee' => $topUpFee->jsonSerialize(),
                'partner_pays' => $topUp->plus($topUpFee)->jsonSerialize(),
            ],
        ];
    }

    /**
     * Whether a storefront's customers cover the fee on online orders. Off
     * unless the Partner switched it on: by default the Partner pays.
     */
    public static function customerPays(Website $website): bool
    {
        return (bool) data_get($website->payment_config, 'gateway_fee.customer_pays', false);
    }

    /**
     * Change the rate and who pays on top-ups, audited with what they were.
     */
    public function configure(User $actor, string $percent, bool $topUpPartnerPays): void
    {
        if (! is_numeric($percent)) {
            throw new InvalidArgumentException('The payment gateway fee must be a number.');
        }

        $percent = bcadd($percent, '0', 2);
        $before = ['percent' => $this->percent(), 'topup_partner_pays' => $this->topUpPartnerPays()];

        $this->settings->define(self::PERCENT, 'payment', SettingType::String, self::DEFAULT_PERCENT, label: 'Payment gateway fee (%)');
        $this->settings->define(self::TOPUP_PARTNER_PAYS, 'payment', SettingType::Boolean, true, label: 'Partner pays the gateway fee on top-ups');

        $this->settings->set(self::PERCENT, $percent, $actor->id);
        $this->settings->set(self::TOPUP_PARTNER_PAYS, $topUpPartnerPays, $actor->id);

        $this->audit->handle(new AuditEntry(
            action: 'payment.gateway_fee_updated',
            actorId: $actor->id,
            auditableType: null,
            auditableId: null,
            before: $before,
            after: ['percent' => $percent, 'topup_partner_pays' => $topUpPartnerPays],
            module: 'payment',
        ));
    }
}
