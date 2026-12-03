<?php

namespace App\Domain\Risk\Actions;

use App\Domain\Order\Data\WebsiteOrderSubmission;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Exceptions\WebsiteOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Risk\Enums\RiskListEffect;
use App\Domain\Risk\Enums\RiskListKind;
use App\Domain\Risk\Enums\RiskRule;
use App\Domain\Risk\Models\OrderRiskAssessment;
use App\Domain\Risk\Queries\CustomerOrders;
use App\Domain\Risk\Queries\RiskLists;
use App\Domain\Risk\RiskFingerprint;
use App\Domain\Risk\RiskSettings;
use App\Domain\Website\Models\Website;
use Carbon\CarbonImmutable;

/**
 * Refuse an order before it is taken (D47): a blocked customer, too many orders
 * in too short a time, or the same order twice.
 *
 * The order the customer already has is never shown to whoever is asking: the
 * refusal says only that there is one. A trusted customer is never refused, and
 * an order a Partner takes by hand is not refused for being one of many.
 */
class GuardWebsiteOrder
{
    public function __construct(
        protected RiskSettings $settings,
        protected RiskFingerprint $fingerprint,
        protected RiskLists $lists,
        protected CustomerOrders $orders,
    ) {}

    /**
     * @throws WebsiteOrderRefused
     */
    public function handle(Website $website, WebsiteOrderSubmission $submission): void
    {
        if (! $this->settings->enabled()) {
            return;
        }

        $hashes = [
            RiskRule::MobileRate->value => $this->fingerprint->of(RiskListKind::Mobile, $submission->customer->mobile),
            RiskRule::DeviceRate->value => $this->fingerprint->of(RiskListKind::Device, $submission->client?->deviceId),
            RiskRule::IpRate->value => $this->fingerprint->of(RiskListKind::Ip, $submission->client?->ip),
        ];

        $verdict = $this->lists->verdict(
            $website->business_account_id,
            $hashes[RiskRule::MobileRate->value],
            $hashes[RiskRule::IpRate->value],
            $hashes[RiskRule::DeviceRate->value],
        );

        if ($verdict === RiskListEffect::Allow) {
            return;
        }

        // Where blocked orders are held instead, the order is taken and stopped later.
        if ($verdict === RiskListEffect::Block && $this->settings->refusesBlocked()) {
            throw WebsiteOrderRefused::customerBlocked();
        }

        if ($submission->isManual) {
            return;
        }

        if ($this->settings->ruleOn(RiskRule::DuplicateOrder) && $this->isRepeat($website, $submission)) {
            throw WebsiteOrderRefused::repeatedOrder();
        }

        foreach ([[RiskRule::MobileRate, 'mobile_hash'], [RiskRule::DeviceRate, 'device_hash'], [RiskRule::IpRate, 'ip_hash']] as [$rule, $column]) {
            $hash = $hashes[$rule->value];
            $figures = $this->settings->rule($rule);

            if (! $figures['enabled'] || $hash === null) {
                continue;
            }

            $taken = OrderRiskAssessment::query()
                ->where($column, $hash)
                ->where('is_manual', false)
                ->where('created_at', '>=', CarbonImmutable::now()->subHours($figures['window']))
                ->count();

            if ($taken >= $figures['limit']) {
                throw WebsiteOrderRefused::tooManyOrders();
            }
        }
    }

    protected function isRepeat(Website $website, WebsiteOrderSubmission $submission): bool
    {
        $minutes = $this->settings->rule(RiskRule::DuplicateOrder)['window'];
        $items = collect($submission->items)->pluck('quantity', 'sku')->map(fn ($quantity) => (int) $quantity)->sortKeys()->all();

        return $this->orders->websiteOrders($submission->customer->mobile)
            ->where('website_id', $website->id)
            ->where('placed_at', '>=', CarbonImmutable::now()->subMinutes($minutes))
            // A cancelled order, or a payment that never happened, may be tried again.
            ->whereNotIn('status', [OrderStatus::Cancelled, OrderStatus::PaymentPending])
            ->with('items:id,order_id,sku,quantity')
            ->get()
            ->contains(fn (Order $order) => $order->items->pluck('quantity', 'sku')->map(fn ($quantity) => (int) $quantity)->sortKeys()->all() === $items);
    }
}
