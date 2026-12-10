<?php

namespace App\Domain\Order;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Models\User;
use InvalidArgumentException;
use Throwable;

/**
 * The return charge rate (D55): what share of an order's original delivery
 * charge a parcel coming back costs.
 *
 * One percentage, default 50%, set in Admin → Settings → Payments. It applies
 * to delivery outcomes and to D35 return cases. The rate is frozen on each
 * outcome and case when it is recorded, so a later change never rewrites what
 * was already charged.
 */
class ReturnChargeRate
{
    public const PERCENT = 'delivery.return_charge_percent';

    public const DEFAULT_PERCENT = '50.00';

    public const MAX_PERCENT = '100';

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

    /** Change the rate, audited with what it was. */
    public function configure(User $actor, string $percent): void
    {
        if (! is_numeric($percent) || bccomp($percent, '0', 2) < 0 || bccomp($percent, self::MAX_PERCENT, 2) > 0) {
            throw new InvalidArgumentException('The return charge rate must be between 0 and 100.');
        }

        $percent = bcadd($percent, '0', 2);
        $before = $this->percent();

        $this->settings->define(self::PERCENT, 'delivery', SettingType::String, self::DEFAULT_PERCENT, label: 'Return charge (% of the original delivery charge)');
        $this->settings->set(self::PERCENT, $percent, $actor->id);

        $this->audit->handle(new AuditEntry(
            action: 'delivery.return_charge_rate_updated',
            actorId: $actor->id,
            auditableType: null,
            auditableId: null,
            before: ['percent' => $before],
            after: ['percent' => $percent],
            module: 'order',
        ));
    }
}
