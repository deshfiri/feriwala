<?php

namespace App\Domain\Wholesale;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Wholesale\Data\WholesaleMinimumRules;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\DecimalAmount;
use Throwable;

/**
 * The wholesale minimum order settings (D116): Admin → Settings → Wholesale
 * order settings.
 *
 * Every value lives in the settings table; nothing here is fixed in code but
 * the defaults a fresh install starts from and "Reset to defaults" returns to:
 * at least 3 pieces of every product, and an order of at least ৳500 or at
 * least 6 pieces. A change applies at once to every cart and every new order;
 * an order already placed keeps the rules it was placed under
 * ({@see WholesaleMinimumRules}, kept on the order).
 */
class WholesaleMinimums
{
    public const KEY = 'wholesale.minimum_order';

    /** @var array{enabled: bool, per_product_enabled: bool, per_product: int, order_amount_enabled: bool, order_amount: string, order_quantity_enabled: bool, order_quantity: int, logic: string} */
    public const DEFAULTS = [
        'enabled' => true,
        'per_product_enabled' => true,
        'per_product' => 3,
        'order_amount_enabled' => true,
        'order_amount' => '500.00',
        'order_quantity_enabled' => true,
        'order_quantity' => 6,
        'logic' => WholesaleMinimumRules::LOGIC_OR,
    ];

    /** Above this a setting is a typing slip, not a rule. */
    public const MAXIMUM_QUANTITY = 100000;

    public function __construct(
        protected SettingsRepository $settings,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * The settings as saved, each value checked, falling back to its default.
     *
     * @return array{enabled: bool, per_product_enabled: bool, per_product: int, order_amount_enabled: bool, order_amount: string, order_quantity_enabled: bool, order_quantity: int, logic: string}
     */
    public function settings(): array
    {
        try {
            $stored = $this->settings->get(self::KEY);
        } catch (Throwable) {
            $stored = null;
        }

        $stored = is_string($stored) ? json_decode($stored, true) : $stored;
        $stored = is_array($stored) ? $stored : [];

        $settings = self::DEFAULTS;
        // On out of the box; the test suite switches it off so the tests that
        // are not about minimums keep ordering one piece (D116).
        $settings['enabled'] = (bool) config('wholesale.minimum_order_enabled_by_default', true);

        foreach (['enabled', 'per_product_enabled', 'order_amount_enabled', 'order_quantity_enabled'] as $flag) {
            if (is_bool($stored[$flag] ?? null)) {
                $settings[$flag] = $stored[$flag];
            }
        }

        foreach (['per_product', 'order_quantity'] as $count) {
            $value = $stored[$count] ?? null;

            if (is_int($value) && $value >= 1 && $value <= self::MAXIMUM_QUANTITY) {
                $settings[$count] = $value;
            }
        }

        $amount = $stored['order_amount'] ?? null;

        if (is_string($amount) && is_numeric($amount) && bccomp($amount, '0', 2) === 1) {
            $settings['order_amount'] = $amount;
        }

        if (in_array($stored['logic'] ?? null, [WholesaleMinimumRules::LOGIC_OR, WholesaleMinimumRules::LOGIC_AND], true)) {
            $settings['logic'] = $stored['logic'];
        }

        return $settings;
    }

    /** The rules in force now, for carts and new orders. */
    public function current(): WholesaleMinimumRules
    {
        $settings = $this->settings();

        return WholesaleMinimumRules::fromArray([
            'enabled' => $settings['enabled'],
            'per_product' => $settings['per_product_enabled'] ? $settings['per_product'] : null,
            'order_amount' => $settings['order_amount_enabled'] ? $settings['order_amount'] : null,
            'order_quantity' => $settings['order_quantity_enabled'] ? $settings['order_quantity'] : null,
            'logic' => $settings['logic'],
        ]);
    }

    /**
     * Save new settings, already validated by the caller, and record who and
     * what changed.
     *
     * @param  array{enabled: bool, per_product_enabled: bool, per_product: int, order_amount_enabled: bool, order_amount: string, order_quantity_enabled: bool, order_quantity: int, logic: string}  $values
     */
    public function save(array $values, User $actor, string $action = 'wholesale.minimum_order_updated'): void
    {
        $before = $this->settings();
        $values['order_amount'] = DecimalAmount::parse($values['order_amount'], Currency::BDT)->toDecimal();

        $this->settings->define(self::KEY, 'wholesale', SettingType::Json, self::DEFAULTS, label: 'Wholesale minimum order rules');
        $this->settings->set(self::KEY, $values, $actor->id);

        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $actor->id,
            before: $before,
            after: $this->settings(),
            module: 'wholesale',
        ));
    }

    public function reset(User $actor): void
    {
        $this->save(self::DEFAULTS, $actor, 'wholesale.minimum_order_reset');
    }
}
