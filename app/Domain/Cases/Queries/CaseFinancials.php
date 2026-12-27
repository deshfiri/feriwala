<?php

namespace App\Domain\Cases\Queries;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Damage\Models\DamageCharge;
use App\Domain\Damage\Models\OrderDamage;
use App\Domain\Order\Actions\SettleExchangeShare;
use App\Domain\Order\Enums\ExchangeDeliveryBearer;
use App\Domain\Order\Enums\ReturnChargeKind;
use App\Domain\Order\Enums\ReturnChargeStatus;
use App\Domain\Order\Enums\ReturnParty;
use App\Domain\Order\Models\OrderReturn;
use App\Domain\Order\Models\ReturnCharge;
use App\Domain\PlatformFee\PlatformFeeRates;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;

/**
 * What a case costs and who bears it, as a screen shows it (D35).
 *
 * **Every figure comes from here, already worked out.** The summary rows, the
 * totals and the ledger rows are the server's own — exact decimal money from the
 * case's frozen snapshots and its charge records — and a screen only displays
 * them. Nothing is added, multiplied or compared in the browser.
 *
 * Two audiences, one source:
 *
 *   - **Staff** see every charge, who bears it, its state, the reason, any
 *     reversal or correction, and a link to the wallet transaction when they may
 *     open it.
 *   - **The Partner** sees only their own financial effects: what was charged to
 *     them, what is still owed, what was given back, and — where Banij bears a
 *     cost — that it was covered, with no amount of Banij's accounting.
 *
 * A charge reversed by a correction stays on the list, marked, beside the
 * entry that answers it; the totals count only what stands.
 */
class CaseFinancials
{
    /**
     * @return array<string, mixed>
     */
    public function forReturn(OrderReturn $case, ?User $staff = null): array
    {
        $case->loadMissing(['charges.walletTransaction.wallet', 'order']);

        $currency = Currency::from($case->currency_code);
        $forPartner = $staff === null;
        $bearer = $case->responsible_party;

        $summary = [
            $this->row('original_delivery', $case->original_delivery_charge, 'neutral', note: 'cases.financials.original_delivery_note'),
            $this->row('return_charge', $case->return_charge, 'debit', bearer: $bearer),
        ];

        if ($case->isExchange()) {
            // The replacement's delivery: charged to whoever pays it, or in what the customer pays.
            $deliveryParty = $case->exchange_delivery_bearer === null ? $bearer : $case->exchange_delivery_bearer->party();
            $summary[] = $case->exchange_delivery_bearer === ExchangeDeliveryBearer::Customer
                ? $this->row('exchange_delivery', $case->exchange_delivery_charge, 'neutral', note: 'cases.financials.paid_by_customer')
                : $this->row('exchange_delivery', $case->exchange_delivery_charge, 'debit', bearer: $deliveryParty);

            // The price difference settled like a sale, once the replacement is delivered.
            array_push($summary, ...$this->shareRows($case, $currency, $forPartner));

            if ($case->exchange_customer_due?->isPositive() === true && $case->exchange_payment_method !== null) {
                $summary[] = $this->row('exchange_customer_pays', $case->exchange_customer_due, 'neutral', note: 'cases.financials.customer_pays.'.$case->exchange_payment_method->value);
            }

            if ($case->exchange_additional_due?->isPositive() === true) {
                $summary[] = $this->row('exchange_additional_due', $case->exchange_additional_due, 'neutral', note: 'cases.financials.collected_from_customer');
            }

            if ($case->exchange_refund_due?->isPositive() === true) {
                $summary[] = $this->row('exchange_refund_due', $case->exchange_refund_due, 'credit', note: 'cases.financials.owed_to_customer');
            }
        } else {
            $summary[] = $this->row('product_refund', $case->refund_amount, 'credit', note: 'cases.financials.refund_note');
        }

        if ($case->other_adjustments?->isPositive() === true) {
            $summary[] = $this->row('other_adjustments', $case->other_adjustments, 'credit', note: $case->adjustment_note);
        }

        return $this->assemble(
            $currency,
            $summary,
            $case->charges->all(),
            $forPartner,
            $staff,
        );
    }

    /**
     * The Partner's share of an exchange's price difference (D35, amended
     * 2027-01-16): what Banij took first, as a sale's settlement shows it, and
     * the share itself with what really happened to it — held, waiting for
     * review, held back, credited, charged, or owed.
     *
     * @return list<array<string, mixed>>
     */
    protected function shareRows(OrderReturn $case, Currency $currency, bool $forPartner): array
    {
        $status = $case->exchange_share_status;

        if ($status === null || $status === SettleExchangeShare::NONE) {
            return [];
        }

        // Partly kept, and nobody has recorded how much (D74): the figures are still the
        // whole replacement's, so a Partner reads only that it waits.
        if ($forPartner && $status === SettleExchangeShare::BLOCKED && $case->exchange_share_reason === 'kept_not_recorded') {
            return [$this->row('exchange_partner_share', null, 'credit', note: 'cases.financials.share.blocked.kept_not_recorded')];
        }

        $breakdown = $case->exchange_share_breakdown ?? [];
        $money = fn (string $key): ?Money => is_string($breakdown[$key] ?? null) ? Money::fromDecimal($breakdown[$key], $currency) : null;
        $rows = [];

        $extra = $money('extra_wholesale');

        if ($extra !== null && ! $extra->isZero()) {
            $rows[] = $this->row('exchange_extra_wholesale', $extra->isNegative() ? $extra->negated() : $extra, $extra->isNegative() ? 'credit' : 'debit', note: 'cases.financials.share_parts.extra_wholesale');
        }

        // Up or down with the price difference (D140): below zero, part of the first order's fee back.
        $platformFee = $money('platform_fee');

        if ($platformFee !== null && ! $platformFee->isZero()) {
            $rows[] = $this->row('exchange_platform_fee', $platformFee->absolute(), $platformFee->isNegative() ? 'credit' : 'debit', note: (string) __('cases.financials.share_parts.platform_fee'.($platformFee->isNegative() ? '_back' : ''), [
                'percent' => PlatformFeeRates::shown((string) ($breakdown['platform_fee_percent'] ?? '0')),
            ]));
        }

        if (($cod = $money('cod_charge'))?->isPositive() === true) {
            $rows[] = $this->row('exchange_cod_charge', $cod, 'debit', note: (string) __('cases.financials.share_parts.cod_charge', [
                'percent' => $breakdown['cod_charge_percent'] ?? '1',
                'collected' => ($money('collected') ?? $cod)->format(),
            ]));
        }

        if (($fee = $money('gateway_fee'))?->isPositive() === true) {
            $rows[] = $this->row('exchange_gateway_fee', $fee, 'debit', note: (string) __('cases.financials.share_parts.gateway_fee', ['percent' => $breakdown['gateway_fee_percent'] ?? '']));
        }

        if (($shortfall = $money('cod_shortfall'))?->isPositive() === true) {
            $rows[] = $this->row('exchange_cod_shortfall', $shortfall, 'debit', note: (string) __('cases.financials.share_parts.cod_shortfall', [
                'due' => ($money('due') ?? $shortfall)->format(),
                'collected' => ($money('collected') ?? Money::zero($currency))->format(),
            ]));
        }

        $share = $case->exchange_partner_share;
        $charge = $case->charges->first(fn (ReturnCharge $row) => $row->kind === ReturnChargeKind::ExchangeShare && ! $row->isReversal());
        $shop = ($breakdown['collected_by'] ?? null) === 'shop';

        $note = match ($status) {
            SettleExchangeShare::HOLDING => $share?->isNegative() === true ? 'cases.financials.share.holding_charge' : 'cases.financials.share.holding',
            SettleExchangeShare::REVIEW => 'cases.financials.share.review',
            SettleExchangeShare::BLOCKED => 'cases.financials.share.blocked.'.(in_array($case->exchange_share_reason, ['delivery_reversed', 'return_open', 'damage_open', 'refund_open', 'awaiting_payment', 'kept_not_recorded'], true) ? $case->exchange_share_reason : 'other'),
            SettleExchangeShare::FAILED => 'cases.financials.share.failed',
            SettleExchangeShare::CREDITED => 'cases.financials.share.credited',
            SettleExchangeShare::OWED => $charge?->status === ReturnChargeStatus::Settled ? 'cases.financials.share.owed_collected' : 'cases.financials.share.owed',
            default => 'cases.financials.share.charged',
        };

        $rows[] = $this->row(
            $shop ? 'exchange_banij_part' : 'exchange_partner_share',
            $share === null ? null : ($share->isNegative() ? $share->negated() : $share),
            $share?->isNegative() === true ? 'debit' : 'credit',
            note: $note,
        );

        // The replacement came back after the share was posted (decided 2026-12-14).
        if (($takenBack = $money('taken_back'))?->isPositive() === true) {
            $rows[] = $this->row('exchange_share_taken_back', $takenBack, 'debit', note: 'cases.financials.share.taken_back');
        }

        if (($givenBack = $money('given_back'))?->isPositive() === true) {
            $rows[] = $this->row('exchange_share_given_back', $givenBack, 'credit', note: 'cases.financials.share.given_back');
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    public function forDamage(OrderDamage $damage, ?User $staff = null): array
    {
        $damage->loadMissing(['charges.walletTransaction.wallet', 'dispatch']);

        $currency = Currency::from($damage->currency_code);

        $summary = [
            $this->row('damage_max_value', $damage->max_recoverable_value, 'neutral', note: 'cases.financials.max_value_note'),
            $this->row('damage_loss', $damage->approved_loss_amount, 'debit', bearer: $damage->responsible_party),
        ];

        if ($damage->dispatch !== null) {
            $summary[] = $this->row('damage_delivery', $damage->dispatch->delivery_charge, 'debit', bearer: ReturnParty::Partner);
        }

        return $this->assemble($currency, $summary, $damage->charges->all(), $staff === null, $staff);
    }

    /**
     * @param  array<int, array<string, mixed>>  $summary
     * @param  array<int, ReturnCharge|DamageCharge>  $charges
     * @return array<string, mixed>
     */
    protected function assemble(Currency $currency, array $summary, array $charges, bool $forPartner, ?User $staff): array
    {
        $zero = Money::zero($currency);
        $deducted = $outstanding = $banij = $reversed = $zero;
        $ledger = [];

        foreach ($charges as $charge) {
            if ($charge->isReversal()) {
                $reversed = $reversed->plus($charge->amount);
            } elseif ($charge->status->stands()) {
                if ($charge->bearer === ReturnParty::Banij) {
                    $banij = $banij->plus($charge->amount);
                } elseif ($charge->status === ReturnChargeStatus::Outstanding) {
                    $outstanding = $outstanding->plus($charge->amount);
                } else {
                    $deducted = $deducted->plus($charge->amount);
                }
            }

            // The Partner is not shown Banij's own accounting.
            if ($forPartner && $charge->bearer === ReturnParty::Banij) {
                $ledger[] = $this->coveredRow($charge);

                continue;
            }

            $ledger[] = $this->ledgerRow($charge, $staff);
        }

        $net = $deducted->plus($outstanding);

        return [
            'summary' => $forPartner ? $this->forPartnerSummary($summary) : $summary,
            'ledger' => $ledger,
            'totals' => [
                'deducted' => $deducted->jsonSerialize(),
                'outstanding' => $outstanding->jsonSerialize(),
                'reversed' => $reversed->jsonSerialize(),
                'net_partner' => $net->jsonSerialize(),
                // Banij's own accounting is for staff.
                'banij_cost' => $forPartner ? null : $banij->jsonSerialize(),
            ],
        ];
    }

    /**
     * A Partner is told what falls on them. Where Banij bears a row the amount is
     * left out, and the row says it was covered.
     *
     * @param  array<int, array<string, mixed>>  $summary
     * @return array<int, array<string, mixed>>
     */
    protected function forPartnerSummary(array $summary): array
    {
        return array_map(function (array $row) {
            if (($row['bearer'] ?? null) === ReturnParty::Banij->value) {
                return [...$row, 'amount' => null, 'covered_by_banij' => true];
            }

            return [...$row, 'covered_by_banij' => false];
        }, $summary);
    }

    /**
     * @return array<string, mixed>
     */
    protected function row(string $key, ?Money $amount, string $direction, ?ReturnParty $bearer = null, ?string $note = null): array
    {
        return [
            'key' => $key,
            'label' => (string) __('cases.financials.rows.'.$key),
            'amount' => $amount?->jsonSerialize(),
            'direction' => $direction,
            'bearer' => $bearer?->value,
            'bearer_label' => $bearer?->label(),
            'note' => $note === null ? null : (string) (str_starts_with($note, 'cases.') ? __($note) : $note),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function ledgerRow(ReturnCharge|DamageCharge $charge, ?User $staff): array
    {
        $kind = $charge->kind;
        $reversal = $charge->isReversal();

        return [
            'id' => $charge->public_id,
            'label' => (string) __('cases.financials.ledger.'.$kind->value.'.'.($reversal ? 'reversal' : 'charge')),
            'kind' => $kind->value,
            'entry_type' => $charge->entry_type,
            'bearer' => $charge->bearer->value,
            'bearer_label' => $charge->bearer->label(),
            'amount' => $charge->amount->jsonSerialize(),
            'direction' => $reversal ? 'credit' : 'debit',
            'status' => $charge->status->value,
            'status_label' => (string) __('cases.financials.status.'.$charge->status->value),
            'status_tone' => $charge->status->tone(),
            // Staff read the reason; it is theirs, not the Partner's.
            'reason' => $staff === null ? null : $charge->reason,
            'posted_at' => $charge->posted_at->toIso8601String(),
            'covered_by_banij' => false,
            'ledger_url' => $this->ledgerUrl($charge->walletTransaction, $staff),
        ];
    }

    /**
     * A Banij-borne row, as a Partner may see it: that it was covered, and nothing more.
     *
     * @return array<string, mixed>
     */
    protected function coveredRow(ReturnCharge|DamageCharge $charge): array
    {
        $reversal = $charge->isReversal();

        return [
            'id' => $charge->public_id,
            'label' => (string) __('cases.financials.ledger.'.$charge->kind->value.'.'.($reversal ? 'reversal' : 'charge')),
            'kind' => $charge->kind->value,
            'entry_type' => $charge->entry_type,
            'bearer' => ReturnParty::Banij->value,
            'bearer_label' => ReturnParty::Banij->label(),
            'amount' => null,
            'direction' => 'neutral',
            'status' => 'covered',
            'status_label' => (string) __('cases.financials.status.covered'),
            'status_tone' => 'neutral',
            'reason' => null,
            'posted_at' => $charge->posted_at->toIso8601String(),
            'covered_by_banij' => true,
            'ledger_url' => null,
        ];
    }

    /**
     * The wallet transaction a charge made, as the viewer may open it: staff with
     * `wallet.view` in the admin ledger, and a Partner in their own wallet.
     */
    protected function ledgerUrl(?WalletTransaction $transaction, ?User $staff): ?string
    {
        if ($transaction === null) {
            return null;
        }

        if ($staff === null) {
            return route('wallet.transactions.show', $transaction->public_id);
        }

        if (! $staff->can(PermissionCatalogue::name(PermissionModule::Wallet, PermissionAction::View))) {
            return null;
        }

        return route('admin.wallets.transactions.show', [$transaction->wallet->public_id, $transaction->public_id]);
    }
}
