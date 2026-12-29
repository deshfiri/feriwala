<?php

namespace Database\Seeders;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Catalog\Models\Product;
use App\Domain\Courier\Models\CourierProvider;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Order\Actions\AddOrderNote;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderNotificationStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Risk\Actions\AssessOrderRisk;
use App\Domain\Risk\Data\ClientSignals;
use App\Domain\Risk\Enums\RiskListKind;
use App\Domain\Risk\Models\CourierCustomerCheck;
use App\Domain\Risk\RiskFingerprint;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCustomer;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Demo orders for trying the admin order screens: every tab, cash and online
 * payments, couriers with tracking numbers, staff notes, and customers whose
 * courier record runs from trusted to risky (or was never checked).
 *
 *     php artisan db:seed --class=DemoOrdersSeeder
 *
 * Statuses are walked one legal step at a time, each step in the order's
 * history, so the activity timeline reads like a real order's. Storefront
 * webhooks are not sent: the shop never heard of these orders.
 *
 * Needs what {@see DemoStorefrontSeeder} needs, and runs it first. Safe to run
 * again: each demo order is recognised by its `DEMO-` storefront reference (or
 * `demo-wholesale:` key) and made only once — orders are never deleted — and
 * each is made in one transaction, so a failed run leaves no half order.
 */
class DemoOrdersSeeder extends Seeder
{
    public const REFERENCE_PREFIX = 'DEMO-';

    /**
     * [name, mobile, district, line 1, courier record per service: [total, delivered, reports]]
     * No courier record: never checked.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: array<string, array{0: int, 1: int, 2: int}>}>
     */
    protected const CUSTOMERS = [
        ['Rahim Uddin', '+8801711000001', 'Dhaka', 'House 12, Road 5, Mirpur 10', ['steadfast' => [42, 40, 0], 'pathao' => [9, 9, 0]]],
        ['Karima Begum', '+8801812000002', 'Chattogram', 'Flat 3B, GEC Circle', ['steadfast' => [18, 15, 0], 'pathao' => [6, 5, 0]]],
        ['Jamal Hossain', '+8801913000003', 'Sylhet', 'Zindabazar, near Blue Water', ['steadfast' => [10, 4, 1]]],
        ['Nusrat Jahan', '+8801614000004', 'Khulna', 'KDA Avenue, Sonadanga', ['steadfast' => [25, 20, 0]]],
        ['Sabbir Ahmed', '+8801515000005', 'Rajshahi', 'Shaheb Bazar, Ghoramara', ['pathao' => [2, 1, 0]]],
        ['Farhana Akter', '+8801716000006', 'Gazipur', 'Tongi, Station Road', ['steadfast' => [30, 12, 2], 'redx' => [6, 2, 0]]],
        ['Tanvir Islam', '+8801817000007', 'Cumilla', 'Kandirpar, Main Road', []],
        ['Mitu Rahman', '+8801318000008', 'Barishal', 'Band Road, Sadar', ['steadfast' => [50, 48, 0]]],
        ['Arif Chowdhury', '+8801919000009', 'Narayanganj', 'Chashara, B.B. Road', ['pathao' => [8, 5, 0]]],
        ['Sharmin Sultana', '+8801720000010', 'Mymensingh', 'Ganginarpar', []],
        ['Rakib Hasan', '+8801821000011', 'Rangpur', 'Jahaj Company More', ['steadfast' => [14, 13, 0]]],
        ['Lima Khatun', '+8801622000012', 'Bogura', 'Satmatha, Sadar', ['steadfast' => [5, 1, 1]]],
    ];

    /**
     * [status, customer, online payment, courier, [sku => quantity], note, hours ago]
     *
     * @return list<array{0: OrderStatus, 1: int, 2: bool, 3: string|null, 4: array<string, int>, 5: string|null, 6: int}>
     */
    protected function orders(): array
    {
        return [
            [OrderStatus::New, 0, false, null, ['DEMO-EARBUDS' => 1], null, 1],
            [OrderStatus::New, 6, false, null, ['DEMO-WATCH' => 1, 'DEMO-BOTTLE' => 2], 'Second order this week from a number couriers report.', 2],
            [OrderStatus::PendingConfirmation, 9, false, null, ['DEMO-PANJABI' => 2], null, 3],
            [OrderStatus::CustomerVerificationPending, 11, false, null, ['DEMO-POWERBANK' => 1], null, 4],
            [OrderStatus::PaymentPending, 1, true, null, ['DEMO-BEDSHEET' => 1], null, 5],
            [OrderStatus::OnHold, 2, false, null, ['DEMO-WATCH' => 2, 'DEMO-EARBUDS' => 1], 'Customer did not pick up; called twice.', 6],
            [OrderStatus::OnHold, 5, false, null, ['DEMO-LAMP' => 1], null, 8],
            [OrderStatus::Confirmed, 3, false, null, ['DEMO-TSHIRT' => 3], null, 10],
            [OrderStatus::Confirmed, 7, false, null, ['DEMO-POLO' => 2], null, 12],
            [OrderStatus::Paid, 0, true, null, ['DEMO-BACKPACK' => 1], null, 14],
            [OrderStatus::Processing, 3, false, null, ['DEMO-FRYPAN' => 1, 'DEMO-KNIFESET' => 1], null, 18],
            [OrderStatus::ReadyForFulfillment, 10, true, null, ['DEMO-BOTTLE' => 4], null, 20],
            [OrderStatus::Packing, 8, false, null, ['DEMO-PANJABI' => 1], 'Gift wrap requested.', 22],
            [OrderStatus::ReadyForPickup, 1, false, null, ['DEMO-EARBUDS' => 2], null, 26],
            [OrderStatus::ReadyForPickup, 4, true, null, ['DEMO-WATCH' => 1], null, 28],
            [OrderStatus::CourierAssigned, 2, false, 'steadfast', ['DEMO-POWERBANK' => 2], null, 32],
            [OrderStatus::CourierAssigned, 9, false, 'pathao', ['DEMO-TSHIRT' => 2, 'DEMO-POLO' => 1], null, 36],
            [OrderStatus::Shipped, 7, false, 'steadfast', ['DEMO-LAMP' => 1], null, 40],
            [OrderStatus::InTransit, 0, true, 'pathao', ['DEMO-BEDSHEET' => 2], null, 48],
            [OrderStatus::DeliveryFailed, 11, false, 'redx', ['DEMO-KNIFESET' => 1], 'Phone switched off at delivery.', 56],
            [OrderStatus::Delivered, 1, false, 'steadfast', ['DEMO-BACKPACK' => 1], null, 72],
            [OrderStatus::Delivered, 3, true, 'steadfast', ['DEMO-FRYPAN' => 2], null, 80],
            [OrderStatus::Completed, 7, false, 'pathao', ['DEMO-BOTTLE' => 1, 'DEMO-TSHIRT' => 1], null, 120],
            [OrderStatus::ReturnRequested, 3, false, 'steadfast', ['DEMO-WATCH' => 1], 'Says the strap is the wrong colour.', 96],
            [OrderStatus::Returned, 5, false, 'steadfast', ['DEMO-PANJABI' => 1], null, 150],
            [OrderStatus::RefundPending, 8, true, null, ['DEMO-EARBUDS' => 1], null, 100],
            [OrderStatus::Cancelled, 2, false, null, ['DEMO-POLO' => 1], null, 110],
            [OrderStatus::Cancelled, 11, false, null, ['DEMO-LAMP' => 2], null, 130],
        ];
    }

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('DemoOrdersSeeder creates demo orders and must never run in production.');
        }

        $this->call(DemoStorefrontSeeder::class);

        $owner = User::query()->where('email', DemoStorefrontSeeder::PARTNER_EMAIL)->firstOrFail();
        $account = BusinessAccount::query()->where('owner_id', $owner->id)->firstOrFail();
        $website = Website::query()->where('business_account_id', $account->id)->orderBy('id')->firstOrFail();
        $staff = User::query()->where('email', 'admin@feriwala.test')->first();
        $products = Product::query()->where('sku', 'like', 'DEMO-%')->get()->keyBy('sku');
        $couriers = CourierProvider::query()->get()->keyBy('code');

        $customers = [];

        foreach (self::CUSTOMERS as [$name, $mobile, , , $records]) {
            $customers[] = WebsiteCustomer::query()->firstOrCreate(
                ['website_id' => $website->id, 'mobile' => $mobile],
                ['name' => $name],
            );
            $this->rememberCourierRecord($mobile, $records);
        }

        $added = 0;

        foreach ($this->orders() as $position => [$status, $who, $online, $courier, $lines, $note, $hoursAgo]) {
            $existing = Order::query()->where('storefront_order_reference', self::reference($position))->first();

            // Already made: only a parcel an interrupted run never booked is added.
            if ($existing !== null) {
                if ($courier !== null && isset($couriers[$courier]) && ! $existing->shipments()->exists()) {
                    $this->ship($existing, $couriers[$courier], $status, $online);
                }

                continue;
            }

            DB::transaction(function () use ($account, $website, $customers, $who, $online, $lines, $products, $position, $hoursAgo, $status, $staff, $courier, $couriers, $note): void {
                $order = $this->websiteOrder($account, $website, $customers[$who], self::CUSTOMERS[$who], $online, $lines, $products->all(), $position, $hoursAgo);

                app(AssessOrderRisk::class)->placed($order, new ClientSignals(
                    ip: '103.'.(100 + $who).'.'.(10 + $position).'.7',
                    browser: $position % 2 === 0 ? 'Chrome on Android' : 'Safari on iPhone',
                    deviceId: 'demo-device-'.$who,
                ));

                $this->walk($order, $this->path($status, $online), $staff, $hoursAgo);

                if ($courier !== null && isset($couriers[$courier])) {
                    $this->ship($order, $couriers[$courier], $status, $online);
                }

                if ($note !== null && $staff !== null) {
                    app(AddOrderNote::class)->handle($order, $staff, $note);
                }
            });

            $added++;
        }

        foreach ([OrderStatus::PaymentPending, OrderStatus::Processing, OrderStatus::Cancelled] as $index => $status) {
            if (Order::query()->where('idempotency_key', 'demo-wholesale:'.$index)->exists()) {
                continue;
            }

            DB::transaction(fn () => $this->wholesaleOrder($account, $owner, $status, $products->all(), $staff, $index));
            $added++;
        }

        $this->command?->info(sprintf('%d demo orders added for %s.', $added, $account->name));
    }

    /** What a shop sells it for; the wholesale price where no retail price was suggested. */
    protected static function retailPrice(Product $product): Money
    {
        return $product->suggested_selling_price ?? $product->wholesale_price;
    }

    protected static function reference(int $position): string
    {
        return self::REFERENCE_PREFIX.str_pad((string) ($position + 1), 4, '0', STR_PAD_LEFT);
    }

    /**
     * What the couriers "said" about a number, kept the way a real check keeps
     * it. Steadfast's answer also carries other couriers' counts (RedX here).
     *
     * @param  array<string, array{0: int, 1: int, 2: int}>  $records
     */
    protected function rememberCourierRecord(string $mobile, array $records): void
    {
        $byService = [];

        foreach ($records as $courier => [$total, $delivered, $reports]) {
            $byService[$courier === 'pathao' ? 'pathao' : 'steadfast'][] = [
                'courier' => $courier,
                'total' => $total,
                'delivered' => $delivered,
                'returned' => $total - $delivered,
                'success_rate' => null,
                'rating' => null,
                'reports' => $reports,
            ];
        }

        foreach ($byService as $service => $answer) {
            CourierCustomerCheck::query()->updateOrCreate(
                ['mobile_hash' => app(RiskFingerprint::class)->of(RiskListKind::Mobile, $mobile), 'provider' => $service],
                ['records' => $answer, 'checked_at' => now()],
            );
        }
    }

    /**
     * @param  array{0: string, 1: string, 2: string, 3: string, 4: array<string, mixed>}  $who
     * @param  array<string, int>  $lines
     * @param  array<string, Product>  $products
     */
    protected function websiteOrder(BusinessAccount $account, Website $website, WebsiteCustomer $customer, array $who, bool $online, array $lines, array $products, int $position, int $hoursAgo): Order
    {
        [$name, $mobile, $district, $street] = $who;
        $insideDhaka = $district === 'Dhaka';
        $delivery = Money::fromDecimal($insideDhaka ? '60.00' : '120.00', Currency::BDT);
        $subtotal = Money::zero(Currency::BDT);

        foreach ($lines as $sku => $quantity) {
            $subtotal = $subtotal->plus(self::retailPrice($products[$sku])->multipliedBy($quantity));
        }

        $total = $subtotal->plus($delivery);
        $placedAt = CarbonImmutable::now()->subHours($hoursAgo);

        $payment = Payment::create([
            'business_account_id' => $account->id,
            'purpose' => PaymentPurpose::WebsiteOrder,
            'status' => $online ? PaymentStatus::Paid : PaymentStatus::Draft,
            'currency_code' => 'BDT',
            'amount' => $total,
            ...($online ? [
                'gateway' => 'sslcommerz',
                'gateway_ownership' => 'platform',
                'funds_destination' => 'platform',
                'website_id' => $website->id,
                'completed_at' => $placedAt->addMinutes(3),
            ] : []),
        ]);

        $address = [
            'name' => $name,
            'mobile' => $mobile,
            'line1' => $street,
            'district' => $district,
            'country' => 'BD',
        ];

        $order = Order::factory()->create([
            'source' => OrderSource::Website,
            'status' => OrderStatus::New,
            'business_account_id' => $account->id,
            'website_id' => $website->id,
            'website_customer_id' => $customer->id,
            'storefront_order_reference' => self::reference($position),
            'placed_by' => null,
            'cart_id' => null,
            'payment_id' => $payment->id,
            'idempotency_key' => 'demo-order:'.Str::ulid(),
            'customer' => ['customer_id' => $customer->public_id, 'name' => $name, 'mobile' => $mobile, 'email' => null, 'is_guest' => true],
            'billing_address' => $address,
            'shipping_address' => $address,
            'subtotal' => $subtotal,
            'delivery' => $delivery,
            'total' => $total,
            'customer_note' => $position % 7 === 3 ? 'Please call before coming.' : null,
            'placed_at' => $placedAt,
            'paid_at' => $online ? $placedAt->addMinutes(3) : null,
        ]);

        $this->lines($order, $lines, $products);

        return $order;
    }

    /**
     * @param  array<string, int>  $lines
     * @param  array<string, Product>  $products
     */
    protected function lines(Order $order, array $lines, array $products): void
    {
        $number = 0;

        foreach ($lines as $sku => $quantity) {
            $product = $products[$sku];
            $price = $order->source === OrderSource::Website ? self::retailPrice($product) : $product->wholesale_price;
            $lineTotal = $price->multipliedBy($quantity);

            OrderItem::create([
                'order_id' => $order->id,
                'line_number' => ++$number,
                'product_id' => $product->id,
                'sku' => $product->sku,
                'product_name' => $product->name,
                'quantity' => $quantity,
                'currency_code' => 'BDT',
                'unit_price' => $price,
                'line_subtotal' => $lineTotal,
                'line_total' => $lineTotal,
                'created_at' => $order->placed_at,
            ]);
        }
    }

    /**
     * The legal steps from a new order to `$to`. An online order is paid
     * before it is worked on; a cash one is confirmed.
     *
     * @return list<OrderStatus>
     */
    protected function path(OrderStatus $to, bool $online): array
    {
        $accepted = $online ? [OrderStatus::PaymentPending, OrderStatus::Paid] : [OrderStatus::Confirmed];
        $packed = [...$accepted, OrderStatus::Processing, OrderStatus::Packing];
        $collected = [...$packed, OrderStatus::ReadyForPickup, OrderStatus::CourierAssigned, OrderStatus::Shipped];
        $delivered = [...$collected, OrderStatus::InTransit, OrderStatus::Delivered];

        return match ($to) {
            OrderStatus::New => [],
            OrderStatus::PendingConfirmation => [OrderStatus::PendingConfirmation],
            OrderStatus::CustomerVerificationPending => [OrderStatus::PendingConfirmation, OrderStatus::CustomerVerificationPending],
            OrderStatus::PaymentPending => [OrderStatus::PaymentPending],
            OrderStatus::OnHold => [OrderStatus::OnHold],
            OrderStatus::Cancelled => [OrderStatus::Cancelled],
            OrderStatus::Confirmed, OrderStatus::Paid => $accepted,
            OrderStatus::Processing => [...$accepted, OrderStatus::Processing],
            OrderStatus::ReadyForFulfillment => [...$accepted, OrderStatus::ReadyForFulfillment],
            OrderStatus::Packing => $packed,
            OrderStatus::ReadyForPickup => [...$packed, OrderStatus::ReadyForPickup],
            OrderStatus::CourierAssigned => [...$packed, OrderStatus::ReadyForPickup, OrderStatus::CourierAssigned],
            OrderStatus::Shipped => $collected,
            OrderStatus::InTransit => [...$collected, OrderStatus::InTransit],
            OrderStatus::DeliveryFailed => [...$collected, OrderStatus::DeliveryFailed],
            OrderStatus::Delivered => $delivered,
            OrderStatus::Completed => [...$delivered, OrderStatus::Completed],
            OrderStatus::ReturnRequested => [...$delivered, OrderStatus::ReturnRequested],
            OrderStatus::Returned => [...$delivered, OrderStatus::ReturnRequested, OrderStatus::ReturnApproved, OrderStatus::Returning, OrderStatus::Returned],
            OrderStatus::RefundPending => [...$accepted, OrderStatus::RefundPending],
            default => throw new RuntimeException("No demo path to {$to->value}."),
        };
    }

    /**
     * Each step with its history row, spread over the time since the order was placed.
     *
     * @param  list<OrderStatus>  $steps
     */
    protected function walk(Order $order, array $steps, ?User $staff, int $hoursAgo): void
    {
        $count = max(1, count($steps));

        foreach ($steps as $index => $step) {
            if ($order->status === $step) {
                continue;
            }

            if ($step === OrderStatus::OnHold) {
                $order->forceFill(['held_at' => now(), 'hold_reason' => 'Courier record looks risky — confirm by phone first.']);
            }

            if ($step === OrderStatus::Cancelled) {
                $order->forceFill(['cancelled_at' => now(), 'cancellation_reason' => 'Customer cancelled on the phone.']);
            }

            $order->transitionWithHistory($step, new StatusChange(
                actorId: $step === OrderStatus::Paid ? null : $staff?->id,
                reason: $step === OrderStatus::Paid ? 'Payment confirmed by the gateway.' : null,
                at: CarbonImmutable::now()->subMinutes((int) (($hoursAgo * 60) * (1 - ($index + 1) / ($count + 1)))),
            ), [
                'source' => $step === OrderStatus::Paid ? OrderStatusChangeSource::System : OrderStatusChangeSource::Staff,
                'notification_status' => OrderNotificationStatus::NotRequired,
            ]);
        }
    }

    protected function ship(Order $order, CourierProvider $courier, OrderStatus $status, bool $online): void
    {
        Shipment::query()->create([
            'order_id' => $order->id,
            'courier_provider_id' => $courier->id,
            'status' => match ($status) {
                OrderStatus::CourierAssigned => OrderCourierStatus::Assigned,
                OrderStatus::Shipped => OrderCourierStatus::PickedUp,
                OrderStatus::InTransit => OrderCourierStatus::InTransit,
                OrderStatus::DeliveryFailed => OrderCourierStatus::FailedDelivery,
                OrderStatus::Returned => OrderCourierStatus::ReturnedToOrigin,
                default => OrderCourierStatus::Delivered,
            },
            'tracking_number' => strtoupper(substr($courier->code->value, 0, 2)).random_int(10000000, 99999999),
            'external_id' => (string) random_int(100000000, 999999999),
            'currency_code' => 'BDT',
            'delivery_charge' => $order->delivery,
            'cod_amount' => $online ? Money::zero(Currency::BDT) : $order->total,
            'pickup_requested_at' => now(),
        ]);
    }

    /**
     * @param  array<string, Product>  $products
     */
    protected function wholesaleOrder(BusinessAccount $account, User $owner, OrderStatus $status, array $products, ?User $staff, int $index): void
    {
        $lines = [['DEMO-TSHIRT' => 20], ['DEMO-BOTTLE' => 12, 'DEMO-FRYPAN' => 6], ['DEMO-LAMP' => 5]][$index];
        $total = Money::zero(Currency::BDT);

        foreach ($lines as $sku => $quantity) {
            $total = $total->plus($products[$sku]->wholesale_price->multipliedBy($quantity));
        }

        $order = Order::factory()->create([
            'business_account_id' => $account->id,
            'placed_by' => $owner->id,
            'idempotency_key' => 'demo-wholesale:'.$index,
            'subtotal' => $total,
            'total' => $total,
            'placed_at' => now()->subDays(2 + $index),
        ]);
        $order->payment?->forceFill(['amount' => $total])->save();

        $this->lines($order, $lines, $products);

        if ($status === OrderStatus::Processing) {
            $paidAt = now()->subDays(2);
            $order->payment?->forceFill(['status' => PaymentStatus::Paid, 'completed_at' => $paidAt])->save();
            $order->forceFill(['paid_at' => $paidAt]);
        }

        $steps = match ($status) {
            OrderStatus::Processing => [OrderStatus::Paid, OrderStatus::Processing],
            OrderStatus::Cancelled => [OrderStatus::Cancelled],
            default => [],
        };

        $this->walk($order, $steps, $staff, 48 + 24 * $index);
    }
}
