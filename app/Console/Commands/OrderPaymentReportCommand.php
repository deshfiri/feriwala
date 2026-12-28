<?php

namespace App\Console\Commands;

use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderPaymentState;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryOutcome;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

/**
 * `php artisan orders:payment "ORD-… ORD-…"` — why each of these orders reads as it
 * does: how far its delivery is, what its payment says to staff and the Partner and
 * to its customer, and where the Partner's profit stands, with what holds it.
 *
 * Reads only, and works nothing out again: what is stored is what it prints.
 * No customer's or business's details are shown.
 */
class OrderPaymentReportCommand extends Command
{
    /** How many orders one run answers for. */
    public const LIMIT = 20;

    protected $signature = 'orders:payment {orders : Order numbers, separated by spaces or commas}';

    protected $description = 'Show what an order\'s payment says and where its Partner profit stands (read-only)';

    public function handle(): int
    {
        $asked = $this->argument('orders');
        $references = Str::of(is_string($asked) ? $asked : '')->upper()->split('/[\s,]+/')->filter()->unique()->values();

        if ($references->isEmpty() || $references->count() > self::LIMIT) {
            $this->components->error('Give 1 to '.self::LIMIT.' order numbers.');

            return self::FAILURE;
        }

        $orders = Order::query()->whereIn('reference', $references)->with(['payment', 'storefrontProfit'])->get()->keyBy('reference');

        foreach ($references as $reference) {
            $order = $orders->get($reference);

            $this->components->twoColumnDetail('<options=bold>'.$reference.'</>', $order === null ? 'No such order' : $order->source->value);

            foreach ($order === null ? [] : $this->facts($order) as $fact => $value) {
                $this->components->twoColumnDetail('  '.$fact, $value);
            }

            $this->newLine();
        }

        $this->components->info('Read-only: nothing was written.');

        return $orders->isEmpty() ? self::FAILURE : self::SUCCESS;
    }

    /** @return array<string, string> */
    protected function facts(Order $order): array
    {
        return [
            'Delivery' => $order->shownDeliveryStatus()->label(),
            ...($order->delivery_status === OrderDeliveryStatus::PartiallyDelivered ? ['What was kept' => $this->kept($order)] : []),
            'Order total' => $order->total->toDecimal(),
            'Paid by' => $order->payment === null ? '—' : ($order->isCashOnDelivery() ? 'Cash on delivery' : 'Online'),
            'Staff and Partner see' => $this->state(OrderPaymentState::withProfit($order)),
            'Customer sees' => $this->state(OrderPaymentState::forOrder($order)),
            ...$this->profit($order->storefrontProfit),
        ];
    }

    protected function kept(Order $order): string
    {
        $outcome = OrderDeliveryOutcome::currentFor($order);

        return match (true) {
            OrderDeliveryOutcome::awaitsCount($order) => 'Not recorded yet',
            $outcome?->nothingKept() === true => 'Nothing',
            default => 'Recorded, collected '.($outcome?->collected_cod_amount?->toDecimal() ?? '—'),
        };
    }

    protected function state(?OrderPaymentState $state): string
    {
        return $state === null ? '—' : (string) __('orders.payment_states.'.$state->value);
    }

    /** @return array<string, string> */
    protected function profit(?PartnerStorefrontProfit $profit): array
    {
        if ($profit === null) {
            return ['Partner profit' => 'None'];
        }

        $reason = 'storefront_profit.reasons.'.$profit->status_reason;

        return [
            'Partner profit' => $profit->status->label(),
            ...($profit->status_reason === null ? [] : ['Why' => Lang::has($reason) ? (string) __($reason) : $profit->status_reason]),
            'Profit worked out' => $profit->profit_amount?->toDecimal() ?? '—',
            'Credited to the wallet' => $profit->netCredited()->toDecimal(),
            'Delivered' => $this->time($profit->delivered_at),
            '24 hours end' => $this->time($profit->release_at),
            'Credited' => $this->time($profit->released_at),
        ];
    }

    protected function time(?CarbonInterface $time): string
    {
        return $time?->toImmutable()->timezone((string) config('app.timezone'))->format('d M Y, h:i A') ?? '—';
    }
}
