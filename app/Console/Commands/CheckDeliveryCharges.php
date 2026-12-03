<?php

namespace App\Console\Commands;

use App\Domain\Billing\OrderDeliveryCharges;
use Illuminate\Console\Command;

/**
 * `php artisan delivery-charges:check` — the deployment readiness check for
 * customer delivery (D37, D46). Fails while a zone's rate is missing, because
 * customer checkout refuses every order to a zone with no rate. Reads only;
 * changes nothing.
 */
class CheckDeliveryCharges extends Command
{
    protected $signature = 'delivery-charges:check';

    protected $description = 'Fail while a delivery zone has no customer delivery charge';

    public function handle(OrderDeliveryCharges $charges): int
    {
        $missing = $charges->missingRates();

        if ($missing !== []) {
            $this->components->error(OrderDeliveryCharges::NOT_CONFIGURED_MESSAGE);

            foreach ($missing as $area) {
                $this->components->bulletList([$area->label().' has no rate.']);
            }

            return self::FAILURE;
        }

        $this->components->info('Ready: the customer delivery charge of every zone (Inside Dhaka, Sub-Dhaka and Outside Dhaka) is configured.');

        return self::SUCCESS;
    }
}
