<?php

namespace App\Domain\Order;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use InvalidArgumentException;
use RoundingMode;
use Throwable;

/**
 * The return charge (D55, amended 2026-12-14): what a parcel coming back costs.
 *
 * Set in Admin → Delivery settings, either as a share of the order's original
 * delivery charge (default 50%) or as one fixed amount for every return. It
 * applies to delivery outcomes and to D35 return cases. The charge is frozen
 * on each outcome and case when it is recorded, so a later change never
 * rewrites what was already charged.
 */
class ReturnChargeRate
{
    public const PERCENT = 'delivery.return_charge_percent';

    public const DEFAULT_PERCENT = '50.00';

    public const MAX_PERCENT = '100';

    /** `percent` (a share of the delivery charge) or `fixed` (one amount). */
    public const MODE = 'delivery.return_charge_mode';

    /** The fixed amount for every return, in flat Taka, when the mode is fixed. */
    public const AMOUNT = 'delivery.return_charge_amount';

    public const MODES = ['percent', 'fixed'];

    public function __construct(
        protected SettingsRepository $settings,
        protected RecordAuditLog $audit,
    ) {}

    /** The rate, in percent, as an exact decimal string ("50.00"). */
    public function percent(): string
    {
        try {
            $value = $this->settings->get(self::PERCENT);
        } catch (Throwable) {
            $value = null;
        }

        return is_string($value) && is_numeric($value) && bccomp($value, '0', 2) >= 0 && bccomp($value, self::MAX_PERCENT, 2) <= 0
            ? bcadd($value, '0', 2)
            : self::DEFAULT_PERCENT;
    }

    /** `percent` or `fixed`; a share of the delivery charge unless set otherwise. */
    public function mode(): string
    {
        $value = $this->read(self::MODE);

        return in_array($value, self::MODES, true) ? $value : 'percent';
    }

    public function isPercent(): bool
    {
        return $this->mode() === 'percent';
    }

    /** The fixed amount for every return, or null when none is set. */
    public function fixedAmount(Currency $currency): ?Money
    {
        $value = $this->read(self::AMOUNT);

        return is_string($value) && is_numeric($value) && bccomp($value, '0', 2) >= 0
            ? Money::fromDecimal(bcadd($value, '0', 2), $currency)
            : null;
    }

    /**
     * What a parcel coming back costs for an order whose original delivery
     * charge was `$delivery`: the share of it, or the fixed amount. A free
     * delivery has nothing to take a share of, so its share is nothing.
     */
    public function chargeFor(Money $delivery): Money
    {
        if (! $this->isPercent()) {
            return $this->fixedAmount($delivery->currency) ?? Money::zero($delivery->currency);
        }

        return $delivery->percentage($this->percent(), RoundingMode::HalfAwayFromZero);
    }

    /**
     * The setting as the delivery settings page shows it.
     *
     * @return array{mode: string, percent: string, amount: array<string, string>|null, max: string}
     */
    public function toArray(Currency $currency): array
    {
        return [
            'mode' => $this->mode(),
            'percent' => $this->percent(),
            'amount' => $this->fixedAmount($currency)?->jsonSerialize(),
            'max' => self::MAX_PERCENT,
        ];
    }

    /** Change the charge, audited with what it was. */
    public function configure(User $actor, string $mode, ?string $percent = null, ?Money $amount = null): void
    {
        if (! in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException('The return charge is a percentage or a fixed amount.');
        }

        if ($mode === 'percent' && ($percent === null || ! is_numeric($percent) || bccomp($percent, '0', 2) < 0 || bccomp($percent, self::MAX_PERCENT, 2) > 0)) {
            throw new InvalidArgumentException('The return charge rate must be between 0 and 100.');
        }

        if ($mode === 'fixed' && ($amount === null || $amount->isNegative())) {
            throw new InvalidArgumentException('The fixed return charge must be an amount of zero or more.');
        }

        $before = ['mode' => $this->mode(), 'percent' => $this->percent(), 'amount' => $this->read(self::AMOUNT)];

        $this->settings->define(self::MODE, 'delivery', SettingType::String, 'percent', label: 'Return charge: a percentage or a fixed amount');
        $this->settings->set(self::MODE, $mode, $actor->id);

        if ($mode === 'percent') {
            $this->settings->define(self::PERCENT, 'delivery', SettingType::String, self::DEFAULT_PERCENT, label: 'Return charge (% of the original delivery charge)');
            $this->settings->set(self::PERCENT, bcadd((string) $percent, '0', 2), $actor->id);
        } else {
            $this->settings->define(self::AMOUNT, 'delivery', SettingType::String, '0.00', label: 'Return charge (a fixed amount for every return)');
            $this->settings->set(self::AMOUNT, $amount->toDecimal(), $actor->id);
        }

        $this->audit->handle(new AuditEntry(
            action: 'delivery.return_charge_rate_updated',
            actorId: $actor->id,
            auditableType: null,
            auditableId: null,
            before: $before,
            after: ['mode' => $mode, 'percent' => $this->percent(), 'amount' => $this->read(self::AMOUNT)],
            module: 'order',
        ));
    }

    protected function read(string $key): mixed
    {
        try {
            return $this->settings->get($key);
        } catch (Throwable) {
            return null;
        }
    }
}
