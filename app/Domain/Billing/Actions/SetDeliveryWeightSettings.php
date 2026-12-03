<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\DeliveryWeightSettings;
use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Website\Jobs\AnnounceDeliveryChanged;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use InvalidArgumentException;

/**
 * Set what a heavy customer order adds to its delivery charge (D46). Audited,
 * and every storefront is told.
 */
class SetDeliveryWeightSettings
{
    public function __construct(
        protected SettingsRepository $settings,
        protected DeliveryWeightSettings $current,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @param  array<string, Money>  $perKg  by zone code, every zone given
     */
    public function handle(User $actor, int $includedGrams, int $defaultItemGrams, array $perKg): void
    {
        if ($includedGrams < 0 || $defaultItemGrams < 0) {
            throw new InvalidArgumentException('A weight cannot be negative.');
        }

        foreach (DeliveryArea::cases() as $zone) {
            if (! isset($perKg[$zone->value]) || $perKg[$zone->value]->isNegative()) {
                throw new InvalidArgumentException('A delivery charge cannot be negative.');
            }
        }

        $before = $this->snapshot();

        $this->settings->define(DeliveryWeightSettings::INCLUDED_GRAMS, 'delivery', SettingType::Integer, label: 'Weight a customer delivery charge covers (grams)');
        $this->settings->define(DeliveryWeightSettings::DEFAULT_ITEM_GRAMS, 'delivery', SettingType::Integer, label: 'Weight of a product with none recorded (grams)');
        $this->settings->set(DeliveryWeightSettings::INCLUDED_GRAMS, $includedGrams, $actor->id);
        $this->settings->set(DeliveryWeightSettings::DEFAULT_ITEM_GRAMS, $defaultItemGrams, $actor->id);

        foreach (DeliveryArea::cases() as $zone) {
            $key = DeliveryWeightSettings::perKgKey($zone);

            $this->settings->define($key, 'delivery', SettingType::Money, label: 'Extra delivery charge per kg — '.$zone->label());
            $this->settings->set($key, $perKg[$zone->value], $actor->id);
        }

        $after = $this->snapshot();

        if ($after === $before) {
            return;
        }

        $this->audit->handle(new AuditEntry(
            action: 'delivery_settings.weight_charge_updated',
            actorId: $actor->id,
            before: $before,
            after: $after,
            module: 'delivery_settings',
        ));

        AnnounceDeliveryChanged::dispatch()->afterCommit();
    }

    /**
     * @return array<string, int|string>
     */
    protected function snapshot(): array
    {
        $perKg = [];

        foreach (DeliveryArea::cases() as $zone) {
            $perKg['per_kg_'.$zone->value] = $this->current->perKg($zone, Currency::base())->toDecimal();
        }

        return [
            'included_grams' => $this->current->includedGrams(),
            'default_item_grams' => $this->current->defaultItemGrams(),
            ...$perKg,
        ];
    }
}
