<?php

namespace App\Domain\Risk\Actions;

use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Risk\Courier\CourierHistory;
use App\Domain\Risk\Data\ClientSignals;
use App\Domain\Risk\Enums\RiskListEffect;
use App\Domain\Risk\Enums\RiskListKind;
use App\Domain\Risk\Enums\RiskRule;
use App\Domain\Risk\Models\OrderRiskAssessment;
use App\Domain\Risk\Queries\CustomerOrders;
use App\Domain\Risk\Queries\CustomerVerification;
use App\Domain\Risk\Queries\RiskLists;
use App\Domain\Risk\RiskFingerprint;
use App\Domain\Risk\RiskSettings;
use App\Domain\Website\CheckoutVerification;
use Carbon\CarbonImmutable;

/**
 * Work out how risky one order looks, and keep the answer with its reasons (D47).
 *
 * Only what is already known is read: the customer's earlier orders, where this
 * one came from, what is in it, and whatever a courier service last answered.
 * Nothing here contacts anybody, and nothing here stops an order.
 */
class AssessOrderRisk
{
    public function __construct(
        protected RiskSettings $settings,
        protected RiskFingerprint $fingerprint,
        protected RiskLists $lists,
        protected CustomerOrders $orders,
        protected CustomerVerification $verification,
        protected CourierHistory $couriers,
        protected CheckoutVerification $checkout,
    ) {}

    /**
     * The first look, when the order is placed.
     */
    public function placed(Order $order, ClientSignals $client, bool $isManual = false): OrderRiskAssessment
    {
        $mobile = $this->mobileOf($order);

        /** @var OrderRiskAssessment $assessment */
        $assessment = OrderRiskAssessment::query()->firstOrNew(['order_id' => $order->id]);
        $assessment->forceFill([
            'business_account_id' => $order->business_account_id,
            'website_id' => $order->website_id,
            'mobile_hash' => $this->fingerprint->of(RiskListKind::Mobile, $mobile),
            'ip_hash' => $this->fingerprint->of(RiskListKind::Ip, $client->ip),
            'device_hash' => $this->fingerprint->of(RiskListKind::Device, $client->deviceId),
            'ip_masked' => RiskFingerprint::maskIp($client->ip),
            'browser' => $client->browser,
            'is_manual' => $isManual,
        ]);

        return $this->score($order, $assessment, codeVerified: false);
    }

    /**
     * Another look, once more is known: the customer entered their code, or a
     * courier service answered. An order with no first look is left alone.
     */
    public function again(Order $order, ?bool $codeVerified = null): ?OrderRiskAssessment
    {
        /** @var OrderRiskAssessment|null $assessment */
        $assessment = OrderRiskAssessment::query()->where('order_id', $order->id)->first();

        return $assessment === null ? null : $this->score($order, $assessment, $codeVerified ?? $this->verification->byCode($order));
    }

    /**
     * Whether the customer is still to enter a code. Every cash order starts in
     * this status, also in a shop that asks for none.
     */
    protected function awaitsCode(Order $order): bool
    {
        return $order->status === OrderStatus::CustomerVerificationPending
            && $order->website !== null
            && $this->checkout->requiredFor($order->website);
    }

    protected function score(Order $order, OrderRiskAssessment $assessment, bool $codeVerified): OrderRiskAssessment
    {
        $verdict = $this->lists->verdict(
            $order->business_account_id,
            $assessment->mobile_hash,
            $assessment->ip_hash,
            $assessment->device_hash,
        );
        $signals = $this->signals($order, $assessment, $codeVerified);

        if ($verdict === RiskListEffect::Block) {
            $signals = [['rule' => 'blocked', 'points' => 100], ...$signals];
        }

        $points = array_sum(array_column($signals, 'points'));
        $score = $verdict === RiskListEffect::Allow ? 0 : max(0, min(100, $points));

        $assessment->forceFill([
            'score' => $score,
            'level' => $this->settings->levelFor($score),
            'signals' => $signals,
            'is_whitelisted' => $verdict === RiskListEffect::Allow,
        ])->save();

        return $assessment;
    }

    /**
     * @return list<array{rule: string, points: int, detail?: array<string, int>}>
     */
    protected function signals(Order $order, OrderRiskAssessment $assessment, bool $codeVerified): array
    {
        $signals = [];
        $found = function (RiskRule $rule, ?int $count = null) use (&$signals): void {
            $figures = $this->settings->rule($rule);
            $points = $rule->kind() === RiskRule::REDUCE ? -$figures['points'] : $figures['points'];
            $signals[] = ['rule' => $rule->value, 'points' => $points]
                + ($count === null ? [] : ['detail' => ['count' => $count, 'limit' => $figures['limit']]]);
        };
        $on = fn (RiskRule $rule): bool => $this->settings->ruleOn($rule);
        $limit = fn (RiskRule $rule): int => $this->settings->rule($rule)['limit'];

        $mobile = $this->mobileOf($order);
        $past = $mobile === null ? collect() : $this->orders->all($mobile, null, $order->id);
        $stats = CustomerOrders::stats($past);

        if ($on(RiskRule::FailedDeliveries) && $stats['returned'] >= $limit(RiskRule::FailedDeliveries) && $stats['returned'] > $stats['delivered']) {
            $found(RiskRule::FailedDeliveries, $stats['returned']);
        }

        if ($on(RiskRule::OpenOrders) && $stats['incomplete'] >= $limit(RiskRule::OpenOrders)) {
            $found(RiskRule::OpenOrders, $stats['incomplete']);
        }

        foreach ([[RiskRule::SharedDevice, 'device_hash'], [RiskRule::SharedIp, 'ip_hash']] as [$rule, $column]) {
            if (! $on($rule) || $assessment->{$column} === null) {
                continue;
            }

            // How many different numbers ordered from here, this one included.
            $numbers = OrderRiskAssessment::query()
                ->where($column, $assessment->{$column})
                ->where('is_manual', false)
                ->where('created_at', '>=', $this->since($rule))
                ->where('mobile_hash', '!=', $assessment->mobile_hash)
                ->distinct()
                ->count('mobile_hash') + 1;

            if ($numbers >= $limit($rule)) {
                $found($rule, $numbers);
            }
        }

        if ($on(RiskRule::ManyDistricts)) {
            $since = $this->since(RiskRule::ManyDistricts);
            $here = is_array($order->shipping_address) ? mb_strtolower(trim((string) ($order->shipping_address['district'] ?? ''))) : '';
            $districts = $past->filter(fn (array $row) => $row['district'] !== null && $row['placed_at']->greaterThanOrEqualTo($since))
                ->pluck('district')
                ->push($here)
                ->filter()
                ->unique()
                ->count();

            if ($districts >= $limit(RiskRule::ManyDistricts)) {
                $found(RiskRule::ManyDistricts, $districts);
            }
        }

        if ($on(RiskRule::HighValue) && $stats['delivered'] === 0 && bccomp($order->total->toDecimal(), (string) $limit(RiskRule::HighValue), 2) >= 0) {
            $found(RiskRule::HighValue);
        }

        $pieces = (int) $order->items()->sum('quantity');

        if ($on(RiskRule::HighQuantity) && $pieces >= $limit(RiskRule::HighQuantity)) {
            $found(RiskRule::HighQuantity, $pieces);
        }

        if ($on(RiskRule::FakeName) && self::looksMadeUp((string) ($order->customer['name'] ?? ''))) {
            $found(RiskRule::FakeName);
        }

        if ($on(RiskRule::ShortAddress)) {
            $line = is_array($order->shipping_address) ? (string) ($order->shipping_address['line1'] ?? '') : '';
            $letters = mb_strlen((string) preg_replace('/[^\p{L}\p{M}\p{N}]/u', '', $line));

            if ($letters < $limit(RiskRule::ShortAddress)) {
                $found(RiskRule::ShortAddress, $letters);
            }
        }

        if ($assessment->is_manual && $on(RiskRule::DuplicateOrder) && $this->hasTwin($order)) {
            $signals[] = ['rule' => RiskRule::DuplicateOrder->value, 'points' => 20];
        }

        // Only a shop that asks for no code has an order nobody verified; one
        // still waiting for its code has simply not got that far.
        if ($codeVerified) {
            if ($on(RiskRule::CodeVerified)) {
                $found(RiskRule::CodeVerified);
            }
        } elseif ($on(RiskRule::NotVerified) && ! $assessment->is_manual && $order->isCashOnDelivery() && ! $this->awaitsCode($order)) {
            $found(RiskRule::NotVerified);
        }

        if ($on(RiskRule::PastDelivered) && $stats['delivered'] >= $limit(RiskRule::PastDelivered) && $stats['delivered'] > $stats['returned']) {
            $found(RiskRule::PastDelivered, $stats['delivered']);
        }

        $courier = $mobile === null ? null : $this->couriers->summaryOf($this->couriers->remembered($mobile));

        if ($courier !== null) {
            $enough = $courier['total'] === null || $courier['total'] >= CourierHistory::ENOUGH_PARCELS;

            if ($on(RiskRule::CourierSuccess) && $courier['success_rate'] !== null && $enough && $courier['success_rate'] < $limit(RiskRule::CourierSuccess)) {
                $found(RiskRule::CourierSuccess, $courier['success_rate']);
            }

            if ($on(RiskRule::CourierReports) && $courier['reports'] >= max(1, $limit(RiskRule::CourierReports))) {
                $found(RiskRule::CourierReports, $courier['reports']);
            }
        }

        return $signals;
    }

    /** The same customer, the same shop, the same things, moments before. */
    protected function hasTwin(Order $order): bool
    {
        $minutes = $this->settings->rule(RiskRule::DuplicateOrder)['window'];
        $items = $order->items()->pluck('quantity', 'sku')->map(fn ($quantity) => (int) $quantity)->sortKeys()->all();
        $mobile = $this->mobileOf($order);

        return $mobile !== null && $this->orders->websiteOrders($mobile)
            ->where('website_id', $order->website_id)
            ->whereKeyNot($order->id)
            ->where('placed_at', '>=', $order->placed_at->subMinutes($minutes))
            ->where('status', '!=', OrderStatus::Cancelled)
            ->with('items:id,order_id,sku,quantity')
            ->get()
            ->contains(fn (Order $other) => $other->items->pluck('quantity', 'sku')->map(fn ($quantity) => (int) $quantity)->sortKeys()->all() === $items);
    }

    protected function since(RiskRule $rule): CarbonImmutable
    {
        return CarbonImmutable::now()->subHours($this->settings->rule($rule)['window']);
    }

    protected function mobileOf(Order $order): ?string
    {
        $mobile = $order->customer['mobile'] ?? null;

        return is_string($mobile) && $mobile !== '' ? $mobile : null;
    }

    /**
     * A name with no letters in it, one letter over and over, or a word people
     * type to get past the form.
     */
    public static function looksMadeUp(string $name): bool
    {
        $letters = mb_strtolower((string) preg_replace('/[^\p{L}\p{M}]/u', '', $name));

        return mb_strlen($letters) < 2
            || preg_match('/^(.)\1+$/u', $letters) === 1
            || in_array($letters, ['test', 'testing', 'asdf', 'asdfgh', 'qwerty', 'abc', 'abcd', 'xyz', 'fake', 'demo', 'na', 'none', 'noname'], true);
    }
}
