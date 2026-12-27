<?php

namespace App\Domain\Risk\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\ExternalStore\Models\ExternalOrder;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\OrderCustomerDetails;
use App\Domain\Restriction\FeatureRestrictions;
use App\Domain\Risk\Courier\CourierHistory;
use App\Domain\Risk\Courier\CourierRecord;
use App\Domain\Risk\Enums\RiskListKind;
use App\Domain\Risk\Enums\RiskRule;
use App\Domain\Risk\Models\CourierCustomerCheck;
use App\Domain\Risk\Models\OrderRiskAssessment;
use App\Domain\Risk\RiskFingerprint;
use App\Domain\Risk\RiskSettings;
use App\Support\Localization\MobileNumber;
use Illuminate\Support\Collection;

/**
 * What the "Check customer history" panel shows about an order's customer (D47).
 *
 * Staff see the customer across every shop. A Partner sees only their own
 * orders with that customer: what was seen in other shops is told as a plain
 * fact with no count, no shop and no order, and where the customer ordered from
 * is not shown at all.
 */
class CustomerHistory
{
    /** Orders listed one by one; the rest are only counted. */
    public const SHOWN = 8;

    public function __construct(
        protected CustomerOrders $orders,
        protected CustomerVerification $verification,
        protected CourierHistory $couriers,
        protected RiskSettings $settings,
        protected RiskFingerprint $fingerprint,
        protected RiskLists $lists,
        protected MobileNumber $mobiles,
        protected FeatureRestrictions $restrictions,
    ) {}

    /** The customer's number on an order, in the form orders are found by. */
    public function mobileOf(Order|ExternalOrder $order): ?string
    {
        $given = $order instanceof Order
            ? (OrderCustomerDetails::of($order)['phone'] ?? null)
            : ($order->customer['phone'] ?? $order->externalCustomer?->phone);

        return is_string($given) && $given !== '' ? $this->mobiles->normalise($given) : null;
    }

    /**
     * @param  BusinessAccount|null  $account  the Partner looking; null for staff
     * @return array<string, mixed>
     */
    public function for(Order|ExternalOrder $order, ?BusinessAccount $account = null): array
    {
        $mobile = $this->mobileOf($order);
        $orders = $mobile === null ? collect() : $this->orders->all($mobile, $account);
        $assessment = $order instanceof Order ? $order->riskAssessment : null;
        $own = array_values($orders->where('kind', 'website')->map(fn (array $row) => $row['id'])->all());

        return [
            'customer' => [
                'name' => $order instanceof Order ? OrderCustomerDetails::of($order)['name'] : ($order->customer['name'] ?? null),
                'phone' => $mobile ?? ($order instanceof Order ? OrderCustomerDetails::of($order)['phone'] : ($order->customer['phone'] ?? null)),
                // Without a number that can be read there is nothing to look up.
                'has_number' => $mobile !== null,
            ],
            'scope' => $account === null ? 'banij' : 'own',
            'verification' => [
                'status' => $status = $order instanceof Order ? $this->verification->of($order) : 'external',
                'label' => __('fraud.verification.'.$status),
                'tone' => match ($status) {
                    CustomerVerification::VERIFIED, CustomerVerification::PAID => 'success',
                    CustomerVerification::WAITING => 'warning',
                    default => 'neutral',
                },
                'times' => $this->verification->timesVerified($own),
            ],
            'risk' => $this->risk($assessment, $account !== null),
            'stats' => CustomerOrders::stats($orders),
            'orders' => $orders->take(self::SHOWN)->map(fn (array $row) => [
                'number' => $row['number'],
                'shop' => $row['shop'],
                'partner' => $account === null ? $row['partner'] : null,
                'status_label' => $row['status_label'],
                'status_tone' => $row['status_tone'],
                'total' => $row['total'],
                'placed_at' => $row['placed_at']->toIso8601String(),
                'current' => $row['public_id'] === $order->public_id,
                'href' => $this->href($row, $account),
            ])->values()->all(),
            'couriers' => $this->couriers($mobile, $order, $account),
            'list' => $this->listState($mobile, $account),
            // What staff stopped for this number on every website (D137); never why.
            'restrictions' => $this->restrictions->forScreensWithLabels($this->restrictions->customer($mobile)),
            'origin' => $account !== null || $assessment === null ? null : [
                'ip' => $assessment->ip_masked,
                'browser' => $assessment->browser,
                'device' => RiskFingerprint::deviceCode($assessment->device_hash),
            ],
            'hold' => $order instanceof Order && $assessment !== null && $assessment->hold_state->value !== 'none' ? [
                'state' => $assessment->isHeld() && $order->status === OrderStatus::OnHold ? 'held' : $assessment->hold_state->value,
                'held_at' => $assessment->held_at?->toIso8601String(),
                // Who decided is told to whoever may know them: staff, or the Partner's own people.
                'reviewed_by' => $account === null || $assessment->reviewer?->businessAccount?->is($account) ? $assessment->reviewer?->name : null,
                'note' => $account === null ? $assessment->review_note : null,
            ] : null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function risk(?OrderRiskAssessment $assessment, bool $forPartner): ?array
    {
        if ($assessment === null || $assessment->mobile_hash === null) {
            return null;
        }

        $signals = [];

        foreach ($assessment->signals as $signal) {
            $rule = RiskRule::tryFrom($signal['rule']);
            $good = $signal['points'] < 0;
            $label = match (true) {
                $rule === null => __('fraud.signals.blocked'),
                $forPartner && $rule->isPlatformWide() => __($good ? 'fraud.signals.elsewhere_good' : 'fraud.signals.elsewhere_bad'),
                default => __('fraud.rules.'.$rule->value.'.found', ['count' => $signal['detail']['count'] ?? 0]),
            };

            // The same plain fact once, however many checks it came from.
            $signals[$label] = ['label' => $label, 'good' => $good, 'points' => $forPartner ? null : $signal['points']];
        }

        return [
            'score' => $assessment->score,
            'level' => $assessment->level->value,
            'level_label' => $assessment->level->label(),
            'tone' => $assessment->level->tone(),
            'is_whitelisted' => $assessment->is_whitelisted,
            'signals' => array_values($signals),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function couriers(?string $mobile, Order|ExternalOrder $order, ?BusinessAccount $account): array
    {
        $allowed = $mobile !== null
            && CourierHistory::localNumber($mobile) !== null
            && ($account === null || $this->settings->on('partner_courier'));
        $ready = $allowed ? array_keys($this->couriers->ready()) : [];
        /** @var Collection<string, CourierCustomerCheck> $known */
        $known = $allowed ? $this->couriers->remembered($mobile) : collect();
        $summary = $known->isEmpty() ? null : $this->couriers->summaryOf($known);

        return [
            'available' => $ready !== [],
            'can_check' => $ready !== [] && $this->couriers->needsAsking($mobile),
            // Asked by itself only while the order still has to be decided on.
            'ask_now' => $ready !== [] && $this->stillOpen($order) && $this->couriers->needsAsking($mobile),
            'checked_at' => $known->max('checked_at')?->toIso8601String(),
            'summary' => $summary,
            // How the rate reads against the shop's own limit (RiskRule::CourierSuccess).
            'summary_tone' => CustomerSuccessRates::tone($summary['success_rate'] ?? null, $summary['total'] ?? null, $this->settings->rule(RiskRule::CourierSuccess)['limit']),
            'records' => array_map(fn (CourierRecord $record) => [
                ...$record->toArray(),
                'label' => self::courierName($record->courier),
                'rating_label' => self::ratingLabel($record->rating),
            ], $this->couriers->recordsOf($known)),
        ];
    }

    /** Before dispatch there is still something to decide. */
    protected function stillOpen(Order|ExternalOrder $order): bool
    {
        return $order instanceof ExternalOrder
            ? in_array($order->source_status, ['pending', 'confirmed', 'processing', 'on-hold', 'unpaid'], true)
            : $order->source === OrderSource::Website && in_array($order->status, [
                OrderStatus::New, OrderStatus::PendingConfirmation, OrderStatus::CustomerVerificationPending,
                OrderStatus::Confirmed, OrderStatus::PaymentPending, OrderStatus::Paid, OrderStatus::OnHold,
                OrderStatus::Processing, OrderStatus::StockReserved, OrderStatus::ReadyForFulfillment,
            ], true);
    }

    /**
     * @return array{state: string|null, reason: string|null}
     */
    protected function listState(?string $mobile, ?BusinessAccount $account): array
    {
        $entry = $this->lists->mobileEntry($account?->id, $this->fingerprint->of(RiskListKind::Mobile, $mobile));

        return ['state' => $entry?->effect->value, 'reason' => $entry?->reason];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    protected function href(array $row, ?BusinessAccount $account): ?string
    {
        return match (true) {
            $row['kind'] === 'website' && $account === null => route('admin.orders.show', $row['public_id']),
            $row['kind'] === 'website' => route('store-orders.show', $row['public_id']),
            $account !== null => route('orders.external.show', $row['public_id']),
            default => null,
        };
    }

    public static function courierName(string $courier): string
    {
        $key = 'fraud.courier.names.'.$courier;
        $name = __($key);

        return $name === $key ? ucfirst($courier) : $name;
    }

    protected static function ratingLabel(?string $rating): ?string
    {
        if ($rating === null) {
            return null;
        }

        $key = 'fraud.courier.ratings.'.$rating;
        $label = __($key);

        return $label === $key ? ucfirst(str_replace('_', ' ', $rating)) : $label;
    }
}
