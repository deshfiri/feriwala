<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Billing\Actions\ProcessRefund;
use App\Domain\Billing\Actions\RefundPaymentToWallet;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductPriceTier;
use App\Domain\Inventory\Models\StockAllocation;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\StockAllocations;
use App\Domain\Inventory\StockEnforcement;
use App\Domain\Order\Actions\AllocateOrderLineSource;
use App\Domain\Order\Actions\AmendWholesaleOrder;
use App\Domain\Order\Actions\CancelHeldOrder;
use App\Domain\Order\Actions\CancelPaidWholesaleOrder;
use App\Domain\Order\Actions\HoldOrder;
use App\Domain\Order\Actions\RequestPartialDeliveryRefund;
use App\Domain\Order\Actions\RequestUndeliveredRefund;
use App\Domain\Order\Data\OrderAmendment;
use App\Domain\Order\Data\OrderDetailsRevision;
use App\Domain\Order\Enums\AllocationSourceType;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\RevisionPaymentConsequence;
use App\Domain\Order\Enums\UndeliveredRefundStatus;
use App\Domain\Order\Exceptions\AllocationRefused;
use App\Domain\Order\Exceptions\OrderRevisionRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderRevision;
use App\Domain\Order\Models\OrderUndeliveredRefund;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Queries\OrderMetrics;
use App\Domain\Wallet\Actions\VerifyLedgerIntegrity;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Domain\Wallet\WalletService;
use App\Models\User;
use App\Notifications\Orders\WholesaleOrderChanged;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Changing a wholesale order the business has paid for (D71). One save is one
 * revision and one charge or refund, the difference against what was really
 * paid; a wallet or a shelf that cannot cover it leaves everything as it was.
 *
 * The world: ten units at ৳500 and ৳100 delivery, ৳5,100 paid online. Forty
 * more units on the shelf, and as many of another product at ৳300.
 */

require_once __DIR__.'/WholesaleOpsFixtures.php';

const WHOLESALE_CHANGE_REASON = 'The business asked for this change.';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Http::preventStrayRequests();
    $this->staff = testPlatformStaff(PlatformRole::SuperAdmin);
    $this->account = websiteTestAccount(extra: [PackageFeature::WholesaleEnabled->value => '1']);
    $warehouse = wholesaleOpsWarehouse();
    $this->stock = wholesaleOpsStock($warehouse);
    $this->stock->product->forceFill(['wholesale_price' => Money::fromDecimal('500.00'), 'name' => 'Cotton panjabi'])->save();
    $this->other = wholesaleOpsStock($warehouse);
    $this->other->product->forceFill(['wholesale_price' => Money::fromDecimal('300.00'), 'name' => 'Silk scarf'])->save();
    $this->order = wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock, 10));
});

/**
 * @param  list<array{0: OrderItem|Product, 1: int, 2?: string|null}>|null  $lines  each a line or a product, its quantity and a price
 * @param  array<string, mixed>  $extra
 */
function wholesaleChangeRequest(?array $lines, array $extra = []): OrderAmendment
{
    return new OrderAmendment(
        details: new OrderDetailsRevision(
            customer: [], shippingAddress: $extra['address'] ?? [], billingAddress: [], customerNote: null, noteGiven: false,
            reason: WHOLESALE_CHANGE_REASON, internalNote: null,
            baseRevision: $extra['base'] ?? test()->order->refresh()->revision_number,
            idempotencyKey: $extra['key'] ?? (string) Str::uuid(),
        ),
        lines: $lines === null ? null : array_map(fn (array $line) => [
            'id' => $line[0] instanceof OrderItem ? $line[0]->public_id : null,
            'sku' => $line[0] instanceof OrderItem ? null : $line[0]->sku,
            'quantity' => $line[1],
            'unit_price' => $line[2] ?? null,
        ], $lines),
        discount: $extra['discount'] ?? null,
        delivery: $extra['delivery'] ?? null,
        passwordConfirmed: true,
        twoFactorEnabled: true,
        extraCharge: $extra['extra'] ?? null,
        extraChargeLabel: $extra['extra_label'] ?? null,
    );
}

function wholesaleChangeLine(?string $sku = null): OrderItem
{
    return test()->order->refresh()->items()->when($sku !== null, fn ($query) => $query->where('sku', $sku))->orderBy('line_number')->firstOrFail();
}

/** @param  array<string, mixed>  $extra */
function wholesaleChangeByStaff(?array $lines, array $extra = []): OrderRevision
{
    return app(AmendWholesaleOrder::class)->handle(test()->staff, test()->order->refresh(), wholesaleChangeRequest($lines, $extra));
}

/** @param  array<string, mixed>  $extra */
function wholesaleChangeByPartner(?array $lines, array $extra = []): OrderRevision
{
    return app(AmendWholesaleOrder::class)->handleForAccount(test()->account->owner, test()->order->refresh(), wholesaleChangeRequest($lines, $extra));
}

function wholesaleChangeWallet(string $credit = '0.00'): Wallet
{
    $wallet = Wallet::query()->where('business_account_id', test()->account->id)->first();

    if ($wallet === null) {
        return websiteTestWallet(test()->account, $credit);
    }

    if (bccomp($credit, '0', 2) > 0) {
        app(WalletService::class)->credit($wallet, LedgerTransactionType::TopUpCredit, Money::fromDecimal($credit), new PostingContext(source: 'test', description: 'Top-up'));
    }

    return $wallet->refresh();
}

/** Everything a change may move, to prove it moved or did not. */
function wholesaleChangeState(): array
{
    $order = test()->order->refresh();
    $shelf = fn (StockItem $stock) => [$stock->refresh()->available, $stock->reserved, $stock->processing];

    return [
        'total' => $order->total->toDecimal(),
        'revision' => $order->revision_number,
        'lines' => $order->items()->orderBy('line_number')->get()->map(fn (OrderItem $item) => $item->quantity.' × '.$item->unit_price->toDecimal())->all(),
        'wallet' => wholesaleChangeWallet()->total->toDecimal(),
        'postings' => WalletTransaction::query()->count(),
        'payments' => Payment::query()->count(),
        'shelf' => $shelf(test()->stock),
        'other' => $shelf(test()->other),
    ];
}

/** Nothing about the money can be told two ways. */
function wholesaleChangeAddsUp(): void
{
    $order = test()->order->refresh();
    $paid = Payment::query()->where(fn ($query) => $query->whereKey($order->payment_id)->orWhere('purpose', PaymentPurpose::WholesaleAdjustment->value))
        ->whereIn('status', ['paid', 'partially_refunded', 'refunded'])->sum('amount');
    $refunded = RefundRequest::query()->where('status', RefundStatus::Processed->value)->sum('amount');

    expect(bcsub((string) $paid, (string) $refunded, 2))->toBe($order->total->toDecimal())
        ->and(app(VerifyLedgerIntegrity::class)->problemsFor(wholesaleChangeWallet()))->toBe([]);
}

describe('more to pay (Scenario A)', function () {
    it('charges the wallet once for everything added, holds the stock, and records it all', function () {
        wholesaleChangeWallet('5000.00');
        Notification::fake();

        // Five more at today's price, and four of another product.
        $revision = wholesaleChangeByStaff([[wholesaleChangeLine(), 15], [$this->other->product, 4]]);

        $payment = Payment::query()->where('purpose', PaymentPurpose::WholesaleAdjustment->value)->sole();
        $debit = WalletTransaction::query()->where('type', LedgerTransactionType::WholesaleOrderDebit->value)->sole();

        // 5 × 500 + 4 × 300.
        expect($revision->total_difference->toDecimal())->toBe('3700.00')
            ->and($revision->payment_consequence)->toBe(RevisionPaymentConsequence::WalletCharged)
            ->and($revision->made_by)->toBe('staff')
            ->and($this->order->refresh()->total->toDecimal())->toBe('8800.00')
            ->and(wholesaleChangeWallet()->total->toDecimal())->toBe('1300.00')
            ->and($debit->amount->toDecimal())->toBe('3700.00')
            ->and($payment->status)->toBe(PaymentStatus::Paid)
            ->and($payment->gateway_reference)->toBe($debit->reference)
            ->and($payment->payable_id)->toBe($this->order->id)
            ->and(Invoice::query()->where('payment_id', $payment->id)->sole()->total->toDecimal())->toBe('3700.00')
            // Ten were already committed; fifteen are now, and four of the other.
            ->and([$this->stock->refresh()->available, $this->stock->reserved, $this->stock->processing])->toBe([35, 0, 15])
            ->and([$this->other->refresh()->available, $this->other->processing])->toBe([46, 4])
            ->and($revision->adjustments()->where('kind', 'wallet_debit')->sole()->detail['wallet_reference'])->toBe($debit->reference);

        Notification::assertSentTo($this->account->owner, WholesaleOrderChanged::class, fn (WholesaleOrderChanged $notice) => $notice->toArray($notice)['event'] === 'orders.wholesale_changed_more'
            && $notice->amount['amount'] === '3700.00');
        wholesaleChangeAddsUp();
    });

    it('refuses a wallet that cannot cover it, with the figures, and changes nothing — staff too', function (string $who) {
        wholesaleChangeWallet('1000.00');
        $before = wholesaleChangeState();

        $change = fn () => $who === 'staff' ? wholesaleChangeByStaff([[wholesaleChangeLine(), 15]]) : wholesaleChangeByPartner([[wholesaleChangeLine(), 15]]);

        expect($change)->toThrow(function (OrderRevisionRefused $refused) {
            expect($refused->refusal)->toBe('wallet_short')->and($refused->field)->toBe('wallet')
                ->and($refused->getMessage())->toContain('2,500.00')->toContain('1,000.00')->toContain('1,500.00');
        });

        expect(wholesaleChangeState())->toBe($before);
    })->with(['staff', 'the business']);

    it('never spends money the wallet is holding for something else', function () {
        $wallet = wholesaleChangeWallet('3000.00');
        app(WalletService::class)->reserve($wallet, LedgerTransactionType::FulfillmentChargeDebit, Money::fromDecimal('1000.00'), new PostingContext(source: 'test', description: 'Set aside'));
        $before = wholesaleChangeState();

        expect(fn () => wholesaleChangeByStaff([[wholesaleChangeLine(), 15]]))->toThrow(OrderRevisionRefused::class)
            ->and(wholesaleChangeState())->toBe($before);
    });

    it('charges for a dearer price, delivery and an additional charge, staff only', function () {
        wholesaleChangeWallet('5000.00');

        $revision = wholesaleChangeByStaff([[wholesaleChangeLine(), 10, '520.00']], ['delivery' => '150.00', 'extra' => '75.50', 'extra_label' => 'Gift packing']);

        // 10 × 20 + 50 + 75.50.
        expect($revision->total_difference->toDecimal())->toBe('325.50')
            ->and($this->order->refresh()->extra_charge->toDecimal())->toBe('75.50')
            ->and($this->order->extra_charge_label)->toBe('Gift packing')
            ->and($this->order->delivery->toDecimal())->toBe('150.00')
            ->and(wholesaleChangeWallet()->total->toDecimal())->toBe('4674.50');
        wholesaleChangeAddsUp();

        // Taken off again: exactly what was paid for it comes back.
        wholesaleChangeByStaff(null, ['extra' => '0']);

        expect(wholesaleChangeWallet()->total->toDecimal())->toBe('4750.00')
            ->and($this->order->refresh()->extra_charge_label)->toBeNull();
        wholesaleChangeAddsUp();
    });

    it('asks what an additional charge is for', function () {
        wholesaleChangeWallet('5000.00');

        expect(fn () => wholesaleChangeByStaff(null, ['extra' => '50.00']))
            ->toThrow(fn (OrderRevisionRefused $refused) => expect($refused->refusal)->toBe('extra_charge_unnamed'));
    });
});

describe('less to pay (Scenario B)', function () {
    it('returns exactly what was paid for the units taken off, whatever the product costs today', function () {
        $this->stock->product->forceFill(['wholesale_price' => Money::fromDecimal('900.00')])->save();

        $revision = wholesaleChangeByStaff([[wholesaleChangeLine(), 6]]);
        $refund = RefundRequest::query()->sole();

        expect($revision->total_difference->toDecimal())->toBe('-2000.00')
            ->and($revision->payment_consequence)->toBe(RevisionPaymentConsequence::WalletRefunded)
            ->and($refund->status)->toBe(RefundStatus::Processed)
            ->and($refund->payment_id)->toBe($this->order->payment_id)
            ->and($refund->amount->toDecimal())->toBe('2000.00')
            // Paid online, so it is money the business may withdraw.
            ->and(wholesaleChangeWallet()->total->toDecimal())->toBe('2000.00')
            ->and(wholesaleChangeWallet()->platform_credit->toDecimal())->toBe('0.00')
            ->and([$this->stock->refresh()->available, $this->stock->processing])->toBe([44, 6])
            ->and($this->order->refresh()->payment->status)->toBe(PaymentStatus::PartiallyRefunded);
        wholesaleChangeAddsUp();
    });

    it('refunds a removed product, a lower price, cheaper delivery and a discount as one amount', function () {
        wholesaleChangeWallet('1200.00');
        wholesaleChangeByStaff([[wholesaleChangeLine(), 10], [$this->other->product, 4]]);
        expect(wholesaleChangeWallet()->total->toDecimal())->toBe('0.00');
        $postings = WalletTransaction::query()->count();

        // The scarves go (1,200), the panjabi drops to 480 (200), delivery to 60 (40), and 100 off.
        $revision = wholesaleChangeByStaff([[wholesaleChangeLine(), 10, '480.00']], ['delivery' => '60.00', 'discount' => '100.00']);

        expect($revision->total_difference->toDecimal())->toBe('-1540.00')
            ->and($this->order->refresh()->total->toDecimal())->toBe('4760.00')
            ->and(wholesaleChangeWallet()->total->toDecimal())->toBe('1540.00')
            // The newest payment first: ৳1,200 back to it, the other ৳340 to the first.
            ->and(RefundRequest::query()->orderBy('id')->pluck('amount')->map->toDecimal()->all())->toBe(['1200.00', '340.00'])
            ->and(WalletTransaction::query()->count())->toBe($postings + 2)
            ->and([$this->other->refresh()->available, $this->other->processing])->toBe([50, 0]);
        wholesaleChangeAddsUp();
    });

    it('returns money spent from the wallet as the kind it was', function () {
        // ৳400 that can only be spent here and ৳1,000 that can be withdrawn.
        $wallet = wholesaleChangeWallet('400.00');
        app(WalletService::class)->credit($wallet, LedgerTransactionType::SalesCredit, Money::fromDecimal('1000.00'), new PostingContext(source: 'test', description: 'Sales'));

        wholesaleChangeByPartner([[wholesaleChangeLine(), 12]]);
        expect(wholesaleChangeWallet()->total->toDecimal())->toBe('400.00')->and($wallet->refresh()->platform_credit->toDecimal())->toBe('0.00');

        wholesaleChangeByPartner([[wholesaleChangeLine(), 10]]);

        expect(wholesaleChangeWallet()->total->toDecimal())->toBe('1400.00')
            ->and($wallet->refresh()->platform_credit->toDecimal())->toBe('400.00');
        wholesaleChangeAddsUp();
    });

    it('takes a discount\'s share off with the units it was given for', function () {
        // ৳500 off ten units: fifty each.
        wholesaleChangeByStaff(null, ['discount' => '500.00']);
        expect(wholesaleChangeWallet()->total->toDecimal())->toBe('500.00');

        $revision = wholesaleChangeByStaff([[wholesaleChangeLine(), 5]]);

        // Five units at 450 each, not at 500.
        expect($revision->total_difference->toDecimal())->toBe('-2250.00')
            ->and($this->order->refresh()->discount->toDecimal())->toBe('250.00');
        wholesaleChangeAddsUp();
    });
});

describe('several things at once, and nothing at all (Scenario C)', function () {
    it('makes one entry for the net of everything, however many things changed', function () {
        wholesaleChangeWallet('1000.00');
        $postings = WalletTransaction::query()->count();

        // Two panjabis off (−1,000), five scarves on (+1,500): ৳500 more.
        $revision = wholesaleChangeByPartner([[wholesaleChangeLine(), 8], [$this->other->product, 5]]);

        expect($revision->total_difference->toDecimal())->toBe('500.00')
            ->and(WalletTransaction::query()->count())->toBe($postings + 1)
            ->and(RefundRequest::query()->count())->toBe(0)
            ->and(wholesaleChangeWallet()->total->toDecimal())->toBe('500.00');
        wholesaleChangeAddsUp();
    });

    it('swaps like for like, or corrects the address, without touching the wallet', function () {
        $this->other->product->forceFill(['wholesale_price' => Money::fromDecimal('500.00')])->save();
        $before = wholesaleChangeState();

        $swap = wholesaleChangeByPartner([[wholesaleChangeLine(), 8], [$this->other->product, 2]]);
        $address = wholesaleChangeByPartner(null, ['address' => ['line_1' => 'House 99, Road 9']]);

        expect($swap->payment_consequence)->toBe(RevisionPaymentConsequence::None)
            ->and($swap->stock_difference)->toHaveCount(2)
            ->and($address->payment_consequence)->toBe(RevisionPaymentConsequence::None)
            ->and($this->order->refresh()->shipping_address['line_1'])->toBe('House 99, Road 9')
            ->and(WalletTransaction::query()->count())->toBe($before['postings'])
            ->and(Payment::query()->count())->toBe($before['payments'])
            ->and(OrderRevision::query()->count())->toBe(2);
        wholesaleChangeAddsUp();
    });
});

describe('what units cost', function () {
    it('sells extra units at today\'s price beside the ones already bought', function () {
        wholesaleChangeWallet('5000.00');
        $this->stock->product->forceFill(['wholesale_price' => Money::fromDecimal('550.00')])->save();

        $revision = wholesaleChangeByPartner([[wholesaleChangeLine(), 13]]);

        expect($revision->total_difference->toDecimal())->toBe('1650.00')
            ->and(wholesaleChangeState()['lines'])->toBe(['10 × 500.00', '3 × 550.00']);
        wholesaleChangeAddsUp();
    });

    it('does not let a business keep a bulk price on fewer units, but lets it remove the product', function () {
        ProductPriceTier::query()->create(['product_id' => $this->stock->product_id, 'min_quantity' => 10, 'unit_price' => Money::fromDecimal('500.00'), 'currency_code' => 'BDT']);
        $this->stock->product->forceFill(['wholesale_price' => Money::fromDecimal('600.00')])->save();

        expect(fn () => wholesaleChangeByPartner([[wholesaleChangeLine(), 4]]))
            ->toThrow(fn (OrderRevisionRefused $refused) => expect($refused->refusal)->toBe('wholesale_below_tier')->and($refused->getMessage())->toContain('10'));

        wholesaleChangeWallet('300.00');
        wholesaleChangeByPartner([[$this->other->product, 1]]);

        expect(wholesaleChangeState()['lines'])->toBe(['1 × 300.00']);
        wholesaleChangeAddsUp();
    });

    it('does not let a business split a line to keep a bulk price on what is left', function () {
        ProductPriceTier::query()->create(['product_id' => $this->stock->product_id, 'min_quantity' => 10, 'unit_price' => Money::fromDecimal('500.00'), 'currency_code' => 'BDT']);
        $this->stock->product->forceFill(['wholesale_price' => Money::fromDecimal('600.00'), 'min_order_quantity' => 5])->save();

        // The same ten units on two lines change nothing yet.
        wholesaleChangeByPartner([[wholesaleChangeLine(), 1], [$this->stock->product, 9]]);
        $one = $this->order->refresh()->items()->where('quantity', 1)->sole();

        expect(fn () => wholesaleChangeByPartner([[$one, 1]]))->toThrow(fn (OrderRevisionRefused $refused) => expect($refused->refusal)->toBe('wholesale_below_minimum'));

        $this->stock->product->refresh()->forceFill(['min_order_quantity' => 1])->save();

        expect(fn () => wholesaleChangeByPartner([[$one, 1]]))->toThrow(fn (OrderRevisionRefused $refused) => expect($refused->refusal)->toBe('wholesale_below_tier'))
            ->and(wholesaleChangeState()['total'])->toBe('5100.00');
        wholesaleChangeAddsUp();
    });

    it('keeps the product\'s least and most', function () {
        $this->stock->product->forceFill(['min_order_quantity' => 5, 'max_order_quantity' => 20])->save();
        wholesaleChangeWallet('50000.00');

        expect(fn () => wholesaleChangeByPartner([[wholesaleChangeLine(), 4]]))->toThrow(fn (OrderRevisionRefused $refused) => expect($refused->refusal)->toBe('wholesale_below_minimum'))
            ->and(fn () => wholesaleChangeByPartner([[wholesaleChangeLine(), 21]]))->toThrow(fn (OrderRevisionRefused $refused) => expect($refused->refusal)->toBe('wholesale_above_maximum'))
            // Two lines of one product are still one product.
            ->and(fn () => wholesaleChangeByPartner([[wholesaleChangeLine(), 10], [$this->stock->product, 11]]))->toThrow(fn (OrderRevisionRefused $refused) => expect($refused->refusal)->toBe('wholesale_above_maximum'));
    });
});

describe('the wholesale minimum order rules (D116)', function () {
    it('holds a change to the rules the order was placed under, for the business and for staff', function (string $who) {
        // Placed under: 3 of every product, and ৳1,000 or 6 pieces.
        $this->order->forceFill(['wholesale_minimums' => ['enabled' => true, 'per_product' => 3, 'order_amount' => '1000.00', 'order_quantity' => 6, 'logic' => 'or']])->save();
        wholesaleChangeWallet('50000.00');
        $change = $who === 'staff' ? 'wholesaleChangeByStaff' : 'wholesaleChangeByPartner';

        // 2 pieces: below 3 of the product.
        expect(fn () => $change([[wholesaleChangeLine(), 2]]))->toThrow(fn (OrderRevisionRefused $refused) => expect($refused->refusal)->toBe('wholesale_requirements')
            ->and($refused->getMessage())->toContain('3 pieces'));

        // 3 pieces at ৳500 is ৳1,500: the amount is met, so the order is.
        $change([[wholesaleChangeLine(), 3]]);

        expect(wholesaleChangeLine()->quantity)->toBe(3);
    })->with(['partner', 'staff']);

    it('refuses a change that leaves neither the amount nor the quantity met, and says what is missing', function () {
        $this->order->forceFill(['wholesale_minimums' => ['enabled' => true, 'per_product' => null, 'order_amount' => '6000.00', 'order_quantity' => 20, 'logic' => 'or']])->save();
        wholesaleChangeWallet('50000.00');

        // 8 at ৳500 is ৳4,000 and 8 pieces: short of ৳6,000 and of 20 pieces.
        expect(fn () => wholesaleChangeByPartner([[wholesaleChangeLine(), 8]]))->toThrow(fn (OrderRevisionRefused $refused) => expect($refused->getMessage())->toContain('৳2,000.00 more or 12 more items'));
    });

    it('keeps an order placed before the rules to each product\'s own minimum, whatever the settings say now', function () {
        config()->set('wholesale.minimum_order_enabled_by_default', true);
        expect($this->order->wholesale_minimums)->toBeNull();
        wholesaleChangeWallet('50000.00');

        wholesaleChangeByPartner([[wholesaleChangeLine(), 1]]);

        expect(wholesaleChangeLine()->quantity)->toBe(1);
    });
});

describe('stock', function () {
    it('refuses more than the shelf holds, and undoes every part of the change', function () {
        wholesaleChangeWallet('90000.00');
        $before = wholesaleChangeState();

        expect(fn () => wholesaleChangeByStaff([[wholesaleChangeLine(), 4], [$this->other->product, 51]]))
            ->toThrow(fn (OrderRevisionRefused $refused) => expect($refused->refusal)->toBe('insufficient_stock'))
            ->and(wholesaleChangeState())->toBe($before);
    });

    it('may use the very units another part of the change gives up', function () {
        wholesaleChangeWallet('90000.00');

        // All fifty: forty on the shelf and the ten this order holds.
        wholesaleChangeByStaff([[wholesaleChangeLine(), 50]]);

        expect([$this->stock->refresh()->available, $this->stock->reserved, $this->stock->processing])->toBe([0, 0, 50]);
    });

    it('gives everything back once when the changed order is cancelled', function () {
        wholesaleChangeWallet('5000.00');
        wholesaleChangeByPartner([[wholesaleChangeLine(), 12], [$this->other->product, 3]]);
        wholesaleChangeByPartner([[wholesaleChangeLine(), 7], [$this->order->refresh()->items()->where('sku', $this->other->product->sku)->sole(), 3]]);

        app(CancelPaidWholesaleOrder::class)->handle($this->order->refresh(), $this->account->owner, 'We no longer need it.');

        expect($this->order->refresh()->status)->toBe(OrderStatus::Refunded)
            // ৳5,000 topped up and ৳5,100 paid online: all of it is in the wallet.
            ->and(wholesaleChangeWallet()->total->toDecimal())->toBe('10100.00')
            ->and([$this->stock->refresh()->available, $this->stock->processing])->toBe([50, 0])
            ->and([$this->other->refresh()->available, $this->other->processing])->toBe([50, 0])
            ->and(Payment::query()->whereNotIn('status', ['refunded'])->count())->toBe(0);
    });

    it('asks for every payment back when the changed order could not be delivered', function () {
        wholesaleChangeWallet('1000.00');
        wholesaleChangeByPartner([[wholesaleChangeLine(), 12]]);

        foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::OutForDelivery, OrderDeliveryStatus::FailedDelivery] as $step) {
            $this->order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);
        }

        $row = app(RequestUndeliveredRefund::class)->handle($this->staff, $this->order->refresh(), 'The business no longer wants it.');

        // ৳5,100 paid online when it was placed, ৳1,000 from the wallet for the change.
        expect($row->amount->toDecimal())->toBe('6100.00')
            ->and($row->refundRequest->payment_id)->toBe($this->order->payment_id)
            ->and(RefundRequest::query()->orderBy('amount')->get()->map(fn (RefundRequest $refund) => $refund->amount->toDecimal())->all())->toBe(['1000.00', '5100.00'])
            ->and(fn () => app(RequestUndeliveredRefund::class)->handle($this->staff, $this->order->refresh(), 'Again.'))->toThrow(InvalidArgumentException::class);

        // The order follows both (D75): the larger one back is not yet all of it.
        [$change, $first] = RefundRequest::query()->orderBy('amount')->get()->all();
        $first->transitionTo(RefundStatus::Approved)->save();
        $first->transitionTo(RefundStatus::Processed)->save();

        expect($row->refresh()->status)->toBe(UndeliveredRefundStatus::Requested)
            ->and($this->order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::FailedDelivery);

        // The wallet is paid once for one refund, even where the first try stopped half way.
        $change->transitionTo(RefundStatus::Approved)->save();
        app(RefundPaymentToWallet::class)->handle($change->payment, $change, $this->order);
        app(ProcessRefund::class)->handle($change, testPlatformStaff(PlatformRole::SuperAdmin), passwordConfirmed: true, twoFactorEnabled: true);

        expect(wholesaleChangeWallet()->total->toDecimal())->toBe('1000.00')
            ->and($row->refresh()->status)->toBe(UndeliveredRefundStatus::Completed)
            ->and($this->order->refresh()->delivery_status)->toBe(OrderDeliveryStatus::Refunded);
    });

    it('keeps an undelivered order from going out again while part of its money went back (D75)', function () {
        wholesaleChangeWallet('1000.00');
        wholesaleChangeByPartner([[wholesaleChangeLine(), 12]]);

        foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped, OrderDeliveryStatus::OutForDelivery, OrderDeliveryStatus::FailedDelivery] as $step) {
            $this->order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'test'), OrderStatusChangeSource::Staff);
        }

        $row = app(RequestUndeliveredRefund::class)->handle($this->staff, $this->order->refresh(), 'The business no longer wants it.');
        [$change, $first] = RefundRequest::query()->orderBy('amount')->get()->all();
        $first->transitionTo(RefundStatus::Rejected)->save();
        expect($row->refresh()->status)->toBe(UndeliveredRefundStatus::Requested);

        $change->transitionTo(RefundStatus::Approved)->save();
        $change->transitionTo(RefundStatus::Processed)->save();

        expect($row->refresh()->status)->toBe(UndeliveredRefundStatus::Completed)
            ->and(OrderUndeliveredRefund::liveFor($this->order->refresh()))->not->toBeNull();
    });
});

describe('who may change what, and when', function () {
    it('keeps prices, discounts and charges from the business', function (array $lines, array $extra) {
        wholesaleChangeWallet('5000.00');
        $before = wholesaleChangeState();
        $lines = $lines === [] ? null : [[wholesaleChangeLine(), ...$lines]];

        expect(fn () => wholesaleChangeByPartner($lines, $extra))
            ->toThrow(fn (OrderRevisionRefused $refused) => expect($refused->refusal)->toBe('account_wholesale_price_staff_only'))
            ->and(wholesaleChangeState())->toBe($before);
    })->with([
        'a lower price' => [[10, '1.00'], []],
        'a discount' => [[], ['discount' => '5000.00']],
        'the delivery charge' => [[], ['delivery' => '0']],
        'an additional charge' => [[], ['extra' => '0']],
    ]);

    it('lets the business change it until Banij starts on it, and staff while it is on hold', function () {
        wholesaleChangeWallet('5000.00');
        app(HoldOrder::class)->handle($this->order, $this->staff, 'Waiting for the business.');

        expect(fn () => wholesaleChangeByPartner([[wholesaleChangeLine(), 11]]))
            ->toThrow(fn (OrderRevisionRefused $refused) => expect($refused->refusal)->toBe('account_wholesale_closed'));

        wholesaleChangeByStaff([[wholesaleChangeLine(), 11]]);

        expect($this->order->refresh()->total->toDecimal())->toBe('5600.00');
    });

    it('refuses once a courier has the parcel, or the order has ended', function () {
        wholesaleChangeWallet('5000.00');
        testLabelledParcel($this->order);

        expect(fn () => wholesaleChangeByStaff([[wholesaleChangeLine(), 11]]))
            ->toThrow(fn (OrderRevisionRefused $refused) => expect($refused->refusal)->toBe('courier_booked'));
    });

    it('refuses to change products on an order nobody has paid for', function () {
        $this->order = wholesaleOpsOrder($this->account, $this->stock, 2);

        expect(fn () => wholesaleChangeByStaff([[wholesaleChangeLine(), 3]]))
            ->toThrow(fn (OrderRevisionRefused $refused) => expect($refused->refusal)->toBe('wholesale_unpaid'));
    });

    it('needs each permission staff use it with', function () {
        wholesaleChangeWallet('5000.00');
        $manager = testPlatformStaff(PlatformRole::OrderManager);

        expect(fn () => app(AmendWholesaleOrder::class)->handle($manager, $this->order, wholesaleChangeRequest([[wholesaleChangeLine(), 11]])))
            ->toThrow(AuthorizationException::class);
    });

    it('is nobody else\'s order to change', function () {
        $stranger = websiteTestAccount(extra: [PackageFeature::WholesaleEnabled->value => '1']);

        foreach (['lines', 'lines.preview'] as $route) {
            $this->actingAs($stranger->owner)->post(route('wholesale.orders.'.$route, $this->order->public_id), [])->assertNotFound();
        }

        $this->get(route('wholesale.orders.products', $this->order->public_id))->assertNotFound();
    });
});

describe('once, however it is sent', function () {
    it('applies the same request once, and refuses one made against an older order', function () {
        wholesaleChangeWallet('5000.00');
        $request = wholesaleChangeRequest([[wholesaleChangeLine(), 11]], ['key' => 'same-click']);
        $stale = wholesaleChangeRequest([[wholesaleChangeLine(), 12]]);
        $amend = app(AmendWholesaleOrder::class);

        $first = $amend->handleForAccount($this->account->owner, $this->order, $request);
        $again = $amend->handleForAccount($this->account->owner, $this->order, $request);

        expect($again->id)->toBe($first->id)
            ->and(wholesaleChangeWallet()->total->toDecimal())->toBe('4500.00')
            ->and(fn () => $amend->handleForAccount($this->account->owner, $this->order, $stale))
            ->toThrow(fn (OrderRevisionRefused $refused) => expect($refused->refusal)->toBe('revision_changed'));
    });

    it('keeps a record nobody can edit or delete', function () {
        $revision = wholesaleChangeByStaff([[wholesaleChangeLine(), 9]]);

        foreach (['order_revisions', 'order_revision_lines', 'order_revision_adjustments'] as $table) {
            expect(fn () => DB::transaction(fn () => DB::table($table)->delete()))->toThrow(QueryException::class)
                ->and(fn () => DB::transaction(fn () => DB::table($table)->update(['created_at' => now()->addDay()])))->toThrow(QueryException::class);
        }

        // Nor the order's figures without one.
        expect(fn () => DB::transaction(fn () => DB::table('orders')->where('id', $this->order->id)->update(['extra_charge' => '5.00', 'extra_charge_label' => 'x', 'total' => DB::raw('total + 5')])))
            ->toThrow(QueryException::class)
            ->and($revision->before_snapshot['lines'][0]['quantity'])->toBe(10)
            ->and($revision->lines()->sole()->quantity_after)->toBe(9);
    });
});

describe('the screens', function () {
    it('shows staff what saving would do, the wallet with it, and writes nothing', function () {
        wholesaleChangeWallet('1000.00');
        $before = wholesaleChangeState();
        $line = wholesaleChangeLine();

        $this->actingAs($this->staff)->postJson(route('admin.orders.amendment-preview', $this->order->public_id), [
            'base_revision' => 0, 'idempotency_key' => 'preview-1', 'lines' => [['id' => $line->public_id, 'sku' => null, 'quantity' => 15, 'unit_price' => null]],
        ])->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('totals.total.amount', '7600.00')
            ->assertJsonPath('totals.difference.amount', '2500.00')
            ->assertJsonPath('settlement.additional.amount', '2500.00')
            ->assertJsonPath('settlement.wallet_available.amount', '1000.00')
            ->assertJsonPath('settlement.shortfall.amount', '1500.00')
            ->assertJsonPath('settlement.refund', null);

        expect(wholesaleChangeState())->toBe($before);
    });

    it('offers the business the editor, the preview, the picker and the save', function () {
        wholesaleChangeWallet('5000.00');
        $this->actingAs($this->account->owner);

        $this->get(route('wholesale.orders.show', $this->order->public_id))->assertInertia(fn (Assert $page) => $page
            ->where('editor.amend.lines_editable', true)
            ->where('editor.amend.can.revise_prices', false)
            ->where('editor.amend.lines.0.quantity', 10));

        $products = $this->getJson(route('wholesale.orders.products', $this->order->public_id).'?search=scarf')->assertOk()->json('data');
        expect($products)->toHaveCount(1)
            ->and($products[0]['price']['amount'])->toBe('300.00')
            ->and($products[0]['stock'])->toBe(50)
            ->and(json_encode($products))->not->toContain('Tejgaon');

        $body = ['base_revision' => 0, 'idempotency_key' => 'save-1', 'reason' => WHOLESALE_CHANGE_REASON, 'lines' => [
            ['id' => wholesaleChangeLine()->public_id, 'sku' => null, 'quantity' => 10, 'unit_price' => null],
            ['id' => null, 'sku' => $products[0]['sku'], 'quantity' => 2, 'unit_price' => null],
        ]];
        $this->postJson(route('wholesale.orders.lines.preview', $this->order->public_id), $body)->assertOk()
            ->assertJsonPath('data.settlement.additional.amount', '600.00')
            ->assertJsonPath('data.settlement.shortfall', null);

        // Sent before the new total was on screen: nothing moves, for the business or staff.
        $this->post(route('wholesale.orders.lines', $this->order->public_id), $body)->assertSessionHasErrors('lines');
        $this->actingAs($this->staff)->post(route('admin.orders.revisions.amend', $this->order->public_id), $body)->assertSessionHasErrors('lines');
        expect($this->order->refresh()->revision_number)->toBe(0);

        $this->actingAs($this->account->owner)->post(route('wholesale.orders.lines', $this->order->public_id), [...$body, 'expected_total' => '5700.00'])->assertSessionHasNoErrors();

        expect($this->order->refresh()->total->toDecimal())->toBe('5700.00')
            ->and(wholesaleChangeWallet()->total->toDecimal())->toBe('4400.00');
    });

    it('puts the shortfall under the wallet when it is saved anyway', function () {
        $body = ['base_revision' => 0, 'expected_total' => '5600.00', 'idempotency_key' => 'short-1', 'reason' => WHOLESALE_CHANGE_REASON, 'lines' => [
            ['id' => wholesaleChangeLine()->public_id, 'sku' => null, 'quantity' => 11, 'unit_price' => null],
        ]];

        $this->actingAs($this->account->owner)->post(route('wholesale.orders.lines', $this->order->public_id), $body)->assertSessionHasErrors('wallet');
        $this->actingAs($this->staff)->post(route('admin.orders.revisions.amend', $this->order->public_id), $body)->assertSessionHasErrors('wallet');
    });
});

describe('what a wider review found', function () {
    it('refuses to bring an order to nothing: that is a cancellation', function () {
        $before = wholesaleChangeState();

        expect(fn () => wholesaleChangeByStaff(null, ['discount' => '5000.00', 'delivery' => '0']))
            ->toThrow(fn (OrderRevisionRefused $refused) => expect($refused->refusal)->toBe('change_to_nothing'))
            ->and(wholesaleChangeState())->toBe($before);
    });

    it('lets only those who may set prices rename the additional charge', function () {
        wholesaleChangeWallet('500.00');
        wholesaleChangeByStaff(null, ['extra' => '50.00', 'extra_label' => 'Packing']);
        $revision = wholesaleChangeByStaff(null, ['extra' => '50.00', 'extra_label' => 'Special packing']);

        expect($revision->sections)->toBe(['pricing'])
            ->and($this->order->refresh()->extra_charge_label)->toBe('Special packing')
            ->and(wholesaleChangeWallet()->total->toDecimal())->toBe('450.00');
    });

    it('holds a price typed on an added product to the permission, the password and two-factor', function () {
        $before = wholesaleChangeState();
        $clerk = User::factory()->staff()->withTwoFactor()->create();
        $clerk->givePermissionTo('order.view', 'order.revise_items');
        // The same product again at ৳1, and the line already paid for left out.
        $request = fn (bool $confirmed) => new OrderAmendment(
            details: wholesaleChangeRequest(null)->details,
            lines: [['id' => null, 'sku' => $this->stock->product->sku, 'quantity' => 10, 'unit_price' => '1.00']],
            discount: null, delivery: null, passwordConfirmed: $confirmed, twoFactorEnabled: true,
        );

        expect(fn () => app(AmendWholesaleOrder::class)->handle($clerk, $this->order->refresh(), $request(true)))->toThrow(AuthorizationException::class)
            ->and(fn () => app(AmendWholesaleOrder::class)->handle($this->staff, $this->order->refresh(), $request(false)))
            ->toThrow(fn (OrderRevisionRefused $refused) => expect($refused->refusal)->toBe('confirmation_required'))
            ->and(wholesaleChangeState())->toBe($before);
    });

    it('never shows the business what staff wrote as their reason', function () {
        wholesaleChangeWallet('2000.00');
        wholesaleChangeByStaff([[wholesaleChangeLine(), 11]]);
        wholesaleChangeByPartner([[wholesaleChangeLine(), 12]]);

        $debits = WalletTransaction::query()->where('type', LedgerTransactionType::WholesaleOrderDebit->value)->orderBy('id')->get();
        expect($debits->pluck('reason')->all())->toBe([null, WHOLESALE_CHANGE_REASON]);
        $this->actingAs($this->account->owner)->get(route('wallet.transactions.show', $debits[0]->public_id))->assertInertia(fn (Assert $page) => $page->where('transaction.reason', null));
    });

    it('sells no more of a product that is in the Trash', function () {
        wholesaleChangeWallet('5000.00');
        $this->stock->product->delete();

        expect(fn () => wholesaleChangeByPartner([[wholesaleChangeLine(), 12]]))->toThrow(fn (OrderRevisionRefused $refused) => expect($refused->refusal)->toBe('wholesale_not_sold'))
            // What was bought may still be reduced.
            ->and(wholesaleChangeByPartner([[wholesaleChangeLine(), 8]])->total_difference->toDecimal())->toBe('-1000.00');
    });

    it('invoices a product with the longest of names', function () {
        wholesaleChangeWallet('1000.00');
        $this->stock->product->forceFill(['name' => str_repeat('Long name ', 16)])->save();
        $revision = wholesaleChangeByPartner([[wholesaleChangeLine(), 11]]);

        $label = DB::table('invoice_lines')->orderByDesc('id')->value('label');
        expect($revision->revision_number)->toBe(1)->and(mb_strlen($label))->toBeLessThanOrEqual(191)->and($label)->toEndWith('10 → 11');
    });

    it('never gives up held units for none, even when stock does not block orders', function () {
        app(StockEnforcement::class)->switchTo(false, $this->staff, 'Partners must always be able to order.');
        wholesaleChangeWallet('90000.00');
        $this->stock->refresh()->forceFill(['available' => 1])->save();
        $before = wholesaleChangeState();

        expect(fn () => wholesaleChangeByPartner([[wholesaleChangeLine(), 15]]))->toThrow(fn (OrderRevisionRefused $refused) => expect($refused->refusal)->toBe('insufficient_stock'))
            ->and(wholesaleChangeState())->toBe($before);
    });

    it('gives units set aside for the business back to it, not to everyone', function () {
        app(StockAllocations::class)->allocate($this->stock->refresh(), $this->account, 20);
        $order = wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock->refresh(), 5));
        $set = fn () => [StockAllocation::query()->sole()->quantity, $this->stock->refresh()->allocated, $this->stock->available];
        expect($set())->toBe([15, 15, 20]);

        $this->order = $order;
        wholesaleChangeWallet('1000.00');
        wholesaleChangeByPartner([[wholesaleChangeLine(), 7]]);
        expect($set())->toBe([13, 13, 20]);

        app(CancelPaidWholesaleOrder::class)->handle($this->order->refresh(), $this->account->owner, 'We no longer need it.');
        expect($set())->toBe([20, 20, 20]);
    });

    it('takes no source for a line that was changed away, and keeps an arranged one when only the price changes', function () {
        $old = wholesaleChangeLine();
        wholesaleChangeByPartner([[$old, 8]]);
        $warehouse = $this->stock->warehouse->public_id;
        $allocate = fn (OrderItem $line) => app(AllocateOrderLineSource::class)->handle($line, AllocationSourceType::Warehouse, $warehouse, $this->staff, 'Chosen by staff.');

        expect(fn () => $allocate($old))->toThrow(AllocationRefused::class, 'no longer on the order');

        $allocate(wholesaleChangeLine());
        expect(fn () => wholesaleChangeByStaff(null, ['discount' => '100.00']))->toThrow(fn (OrderRevisionRefused $refused) => expect($refused->refusal)->toBe('line_source_arranged'))
            ->and(fn () => wholesaleChangeByStaff([[wholesaleChangeLine(), 9, '480.00']]))->toThrow(fn (OrderRevisionRefused $refused) => expect($refused->refusal)->toBe('line_source_arranged'))
            ->and(wholesaleChangeByPartner([[wholesaleChangeLine(), 7]])->revision_number)->toBe(2);
    });

    it('asks for the undelivered part back out of every payment', function () {
        wholesaleChangeWallet('5000.00');
        wholesaleChangeByPartner([[wholesaleChangeLine(), 20]]);

        // ৳5,100 online when it was placed, ৳5,000 from the wallet for the change.
        $last = app(RequestPartialDeliveryRefund::class)->handle($this->staff, $this->order->refresh(), Money::fromDecimal('7000.00'));

        expect(RefundRequest::query()->orderBy('id')->get()->map(fn (RefundRequest $refund) => $refund->amount->toDecimal())->all())->toBe(['5000.00', '2000.00'])
            ->and($last?->payment_id)->toBe($this->order->payment_id)
            ->and(app(RequestPartialDeliveryRefund::class)->handle($this->staff, $this->order->refresh(), Money::fromDecimal('7000.00')))->toBeNull();
    });

    it('tells staff everything a cancellation gives back, and counts only the lines still on the order', function () {
        wholesaleChangeWallet('3000.00');
        wholesaleChangeByPartner([[wholesaleChangeLine(), 14]]);

        $this->actingAs($this->staff)->get(route('admin.orders.show', $this->order->public_id))->assertInertia(fn (Assert $page) => $page->where('can.cancel_refund.amount', '7100.00'));
        $sold = collect(app(OrderMetrics::class)->bestSellers(DashboardFilters::fromRequest(Request::create('/admin/dashboard', 'GET', ['period' => 'last_7_days']))))->firstWhere('sku', $this->stock->product->sku);

        expect($sold['quantity'])->toBe(14)
            ->and(app(CancelHeldOrder::class)->check($this->order->refresh())->refund?->toDecimal())->toBe('7100.00');
    });

    it('puts more units beside a line whose own come from somewhere arranged', function () {
        wholesaleChangeWallet('5000.00');
        app(StockAllocations::class)->allocate($this->stock->refresh(), $this->account, 5);
        $this->order = wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, $this->stock->refresh(), 5));

        // All five set aside are on the order; two more come from what anybody may buy.
        wholesaleChangeByPartner([[wholesaleChangeLine(), 7]]);

        expect(wholesaleChangeState()['lines'])->toBe(['5 × 500.00', '2 × 500.00'])
            ->and(StockAllocation::query()->sole()->quantity)->toBe(0)
            ->and($this->stock->refresh()->available)->toBe(33);

        // Staff set a price and add one in the same save: still two places, one price.
        $lines = $this->order->refresh()->items()->orderBy('line_number')->get();
        wholesaleChangeByStaff([[$lines[0], 6, '480.00'], [$lines[1], 2]]);
        expect(wholesaleChangeState()['lines'])->toEqualCanonicalizing(['2 × 500.00', '5 × 480.00', '1 × 480.00'])
            ->and(StockAllocation::query()->sole()->quantity)->toBe(0)
            ->and($this->stock->refresh()->available)->toBe(32);
    });

    it('asks for nothing when only an address is corrected on an order not paid yet', function () {
        $this->order = wholesaleOpsOrder($this->account, $this->stock->refresh(), 5);
        $preview = app(AmendWholesaleOrder::class)->preview($this->staff, $this->order, wholesaleChangeRequest(null, ['address' => ['line_1' => 'House 99']]));

        expect($preview['ok'])->toBeTrue()
            ->and($preview['settlement']['additional'])->toBeNull()
            ->and($preview['settlement']['shortfall'])->toBeNull();
    });
});
