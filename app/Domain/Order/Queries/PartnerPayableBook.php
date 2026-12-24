<?php

namespace App\Domain\Order\Queries;

use App\Domain\Order\Enums\PartnerPayableStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\PartnerPayable;
use App\Domain\Order\Models\PartnerPayableEntry;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\Search\Search;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;

/**
 * What Partners owe — for sales below their wholesale price (D72) and dues Banij
 * added by hand (D122) — as staff and the Partner themselves read it. Every
 * figure is the record's own: nothing is worked out for a screen.
 */
class PartnerPayableBook
{
    public const PER_PAGE = 25;

    /**
     * @param  int|null  $accountId  the Partner's own only, or every Partner's
     * @param  array{search: string|null, status: string|null, from: string|null, to: string|null}  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function paginate(?int $accountId, array $filters): LengthAwarePaginator
    {
        return $this->matching($accountId, $filters)
            ->with(['order:id,public_id,reference,source', 'businessAccount:id,public_id,name,partner_number', 'raisedBy:id,name'])
            ->withExists('adjustments')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (PartnerPayable $payable) => $this->row($payable, $accountId === null));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{search: string|null, status: string|null, from: string|null, to: string|null}
     */
    public function filters(array $input): array
    {
        $text = fn (string $key): ?string => is_string($input[$key] ?? null) && trim($input[$key]) !== '' ? trim($input[$key]) : null;
        $day = fn (?string $value): ?string => $value !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4)) ? $value : null;

        return [
            'search' => $text('search') === null ? null : mb_substr((string) $text('search'), 0, 100),
            'status' => PartnerPayableStatus::tryFrom((string) $text('status'))?->value,
            'from' => $day($text('from')),
            'to' => $day($text('to')),
        ];
    }

    /**
     * What was owed in all, what has been recovered, what is still owed and what
     * was let go, over the same records the filters leave.
     *
     * @param  array{search: string|null, status: string|null, from: string|null, to: string|null}  $filters
     * @return array{original: array<string, mixed>, outstanding: array<string, mixed>, recovered: array<string, mixed>, reversed: array<string, mixed>, open: int}
     */
    public function totals(?int $accountId, array $filters): array
    {
        $sums = $this->matching($accountId, $filters)->toBase()
            ->selectRaw('COALESCE(SUM(original_amount + increased_amount), 0)::text AS original')
            ->selectRaw('COALESCE(SUM(recovered_amount), 0)::text AS recovered')
            ->selectRaw('COALESCE(SUM(reversed_amount), 0)::text AS reversed')
            ->selectRaw("COUNT(*) FILTER (WHERE status IN ('pending', 'partially_paid')) AS open")
            ->first();

        $money = fn (string $column): Money => Money::fromDecimal((string) ($sums->{$column} ?? '0'), Currency::base());

        return [
            'original' => $money('original')->jsonSerialize(),
            'outstanding' => $money('original')->minus($money('recovered'))->minus($money('reversed'))->jsonSerialize(),
            'recovered' => $money('recovered')->jsonSerialize(),
            'reversed' => $money('reversed')->jsonSerialize(),
            'open' => (int) ($sums->open ?? 0),
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function statuses(): array
    {
        return array_map(fn (PartnerPayableStatus $status) => ['value' => $status->value, 'label' => $status->label()], PartnerPayableStatus::cases());
    }

    /**
     * @return array<string, mixed>
     */
    public function row(PartnerPayable $payable, bool $forStaff): array
    {
        $first = $payable->details['lines'][0] ?? null;
        $order = $payable->order;

        return [
            'id' => $payable->public_id,
            'reference' => $payable->reference,
            'kind' => $payable->isManual() ? 'manual' : 'order',
            'status' => $payable->status->value,
            'status_label' => $this->statusLabel($payable),
            'status_tone' => $payable->status->tone(),
            'order' => $order === null ? null : [
                'reference' => $order->reference,
                'url' => $forStaff
                    ? route('admin.store-orders.show', $order->public_id)
                    : route('store-orders.show', $order->public_id),
            ],
            'reason' => $payable->reason,
            'staff_reference' => $payable->staff_reference,
            'partner' => $forStaff ? [
                'name' => $payable->businessAccount->name,
                'number' => $payable->businessAccount->partner_number,
                'url' => route('admin.accounts.show', $payable->businessAccount->public_id),
            ] : null,
            'product' => is_array($first) ? (string) ($first['product'] ?? '') : null,
            'more_products' => max(0, count($payable->details['lines']) - 1),
            'original' => $payable->original_amount->jsonSerialize(),
            'increased' => $payable->increased_amount->jsonSerialize(),
            'amount' => $payable->amount()->jsonSerialize(),
            // Staff adjusted it at some point (D125).
            'adjusted' => (bool) ($payable->getAttribute('adjustments_exists') ?? $payable->adjustments()->exists()),
            'recovered' => $payable->recovered_amount->jsonSerialize(),
            'reversed' => $payable->reversed_amount->jsonSerialize(),
            'remaining' => $payable->remaining()->jsonSerialize(),
            'created_at' => $payable->created_at->toIso8601String(),
            'settled_at' => $payable->settled_at?->toIso8601String(),
            'reversed_at' => $payable->reversed_at?->toIso8601String(),
        ];
    }

    /** One staff set to nothing (D125) was adjusted, not undone with a sale, and can be raised again. */
    protected function statusLabel(PartnerPayable $payable): string
    {
        return $payable->status === PartnerPayableStatus::Reversed && ! $payable->wasUndoneBySale()
            ? __('payables.adjust.zero_status')
            : $payable->status->label();
    }

    /**
     * One record in full: how it came about, and everything that happened to it.
     *
     * @return array<string, mixed>
     */
    public function detail(PartnerPayable $payable, bool $forStaff): array
    {
        $payable->loadMissing(['order', 'businessAccount', 'raisedBy:id,name', 'entries.walletTransaction.wallet:id,public_id', 'entries.actor:id,name']);
        $currency = Currency::from($payable->currency_code);
        $money = fn (mixed $amount): ?array => is_string($amount) && is_numeric($amount) ? Money::fromDecimal($amount, $currency)->jsonSerialize() : null;
        $breakdown = $payable->details['breakdown'] ?? [];

        return [
            ...$this->row($payable, $forStaff),
            // Staff see who added it; the Partner sees that Banij did.
            'raised_by' => $payable->isManual() ? ($forStaff ? $payable->raisedBy?->name : __('payables.manual.by_banij')) : null,
            'lines' => array_map(fn (array $line) => [
                'product' => (string) ($line['product'] ?? ''),
                'variant' => $line['variant'] ?? null,
                'sku' => $line['sku'] ?? null,
                'quantity' => (int) ($line['quantity'] ?? 0),
                'selling_unit_price' => $money($line['selling_unit_price'] ?? null),
                'wholesale_unit_price' => $money($line['wholesale_unit_price'] ?? null),
                'wholesale_unit_price_when_sold' => $money($line['wholesale_unit_price_when_sold'] ?? null),
                'sold_for' => $money($line['sold_for'] ?? null),
                'wholesale_total' => $money($line['wholesale_total'] ?? null),
                'shortfall' => $money($line['shortfall'] ?? null),
            ], $payable->details['lines']),
            'breakdown' => [
                'below_wholesale' => $money($breakdown['below_wholesale'] ?? null),
                'fees' => $money($breakdown['fees'] ?? null),
                'earned_on_other_products' => $money($breakdown['earned_on_other_products'] ?? null),
            ],
            'entries' => $payable->entries
                ->map(fn (PartnerPayableEntry $entry) => [
                    'id' => $entry->public_id,
                    'type' => $entry->type,
                    'type_label' => __('payables.entries.'.($entry->method === null ? $entry->type : $entry->type.'_'.$entry->method)),
                    'amount' => $entry->amount->jsonSerialize(),
                    'reason' => $entry->reason,
                    // A Partner is not told which member of staff lowered it.
                    'by' => $entry->method === PartnerPayableEntry::BY_STAFF && ! $forStaff ? null : $entry->actor?->name,
                    'transaction' => $this->transaction($entry->walletTransaction, $forStaff),
                    'at' => $entry->created_at->toIso8601String(),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array{reference: string, url: string}|null
     */
    protected function transaction(?WalletTransaction $transaction, bool $forStaff): ?array
    {
        return $transaction === null ? null : [
            'reference' => $transaction->reference,
            'url' => $forStaff
                ? route('admin.wallets.transactions.show', [$transaction->wallet->public_id, $transaction->public_id])
                : route('wallet.transactions.show', $transaction->public_id),
        ];
    }

    /**
     * @param  array{search: string|null, status: string|null, from: string|null, to: string|null}  $filters
     * @return Builder<PartnerPayable>
     */
    protected function matching(?int $accountId, array $filters): Builder
    {
        return PartnerPayable::query()
            ->when($accountId !== null, fn (Builder $query) => $query->where('business_account_id', $accountId))
            ->when($filters['status'] !== null, fn (Builder $query) => $query->where('status', $filters['status']))
            ->when($filters['from'] !== null, fn (Builder $query) => $query->where('created_at', '>=', Carbon::parse((string) $filters['from'])->startOfDay()))
            ->when($filters['to'] !== null, fn (Builder $query) => $query->where('created_at', '<=', Carbon::parse((string) $filters['to'])->endOfDay()))
            ->when($filters['search'] !== null, fn (Builder $query) => Search::in($query, $filters['search'], [
                Search::code('partner_payables.reference'),
                Search::code('partner_payables.staff_reference'),
                Search::text('partner_payables.reason'),
                // The order it is for, and the wallet postings that settled it, by their references.
                Search::custom(word: fn ($any, string $word) => $any
                    ->orWhereIn('partner_payables.order_id', Order::query()->select('orders.id')
                        ->tap(fn (Builder $orders) => Search::in($orders, $word, [Search::code('orders.reference')])))
                    ->orWhereIn('partner_payables.id', PartnerPayableEntry::query()->select('partner_payable_entries.partner_payable_id')
                        ->whereIn('partner_payable_entries.wallet_transaction_id', WalletTransaction::query()->select('wallet_transactions.id')
                            ->tap(fn (Builder $postings) => Search::in($postings, $word, [Search::code('wallet_transactions.reference')]))))),
                // A Partner searches their own records; only staff search by Partner.
                ...($accountId === null ? [Search::partner('partner_payables.business_account_id')] : []),
            ]));
    }
}
