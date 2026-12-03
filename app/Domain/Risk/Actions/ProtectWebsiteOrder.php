<?php

namespace App\Domain\Risk\Actions;

use App\Domain\Order\Data\WebsiteOrderSubmission;
use App\Domain\Order\Exceptions\WebsiteOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Risk\Courier\CourierHistory;
use App\Domain\Risk\Courier\CourierHistorySettings;
use App\Domain\Risk\Data\ClientSignals;
use App\Domain\Risk\Jobs\CheckOrderWithCourier;
use App\Domain\Risk\RiskSettings;
use App\Domain\Website\Models\Website;
use App\Support\Concurrency\DistributedLock;
use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Log\LogManager;
use Throwable;

/**
 * Fraud protection's part in taking an order (D47). Does nothing at all while
 * it is switched off.
 */
class ProtectWebsiteOrder
{
    public function __construct(
        protected RiskSettings $settings,
        protected GuardWebsiteOrder $guard,
        protected AssessOrderRisk $assess,
        protected CourierHistory $couriers,
        protected DistributedLock $lock,
        protected ExceptionHandler $errors,
        protected LogManager $log,
    ) {}

    /**
     * Take the order if it may be taken. One customer's orders are taken one at
     * a time, so two sent together cannot both be the first.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $take
     * @return TReturn
     *
     * @throws WebsiteOrderRefused
     */
    public function around(Website $website, WebsiteOrderSubmission $submission, Closure $take): mixed
    {
        if (! $this->settings->enabled()) {
            return $take();
        }

        return $this->lock->run(
            key: 'risk-order:'.hash('sha256', $submission->customer->mobile),
            callback: function () use ($website, $submission, $take) {
                try {
                    $this->guard->handle($website, $submission);
                } catch (WebsiteOrderRefused $refused) {
                    // Which shop and why; never whose order it was.
                    $this->log->info('Order refused by fraud protection', ['website' => $website->public_id, 'why' => $refused->errorCode]);

                    throw $refused;
                }

                return $take();
            },
            ttlSeconds: 30,
            waitSeconds: 10,
        );
    }

    /**
     * Look at an order just taken. A fault here never costs the customer their order.
     */
    public function assess(Order $order, WebsiteOrderSubmission $submission): void
    {
        if (! $this->settings->enabled()) {
            return;
        }

        try {
            $this->assess->placed($order, $submission->client ?? new ClientSignals, $submission->isManual);

            if ($order->isCashOnDelivery() && $this->settings->on('auto_courier_check') && isset($this->couriers->ready()[CourierHistorySettings::STEADFAST])) {
                CheckOrderWithCourier::dispatch($order->id)->afterCommit();
            }
        } catch (Throwable $fault) {
            $this->errors->report($fault);
        }
    }
}
