<?php

namespace App\Domain\Billing\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Concerns\HasReference;
use App\Concerns\HasStateMachine;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Actions\ReconcileGatewayPayments;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\GatewayOwnership;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\ExchangeRates;
use App\Domain\Order\Actions\AnnounceWebsitePayment;
use App\Domain\Order\Actions\ReinstateCancelledOrder;
use App\Support\Money\Money;
use App\Support\References\ReferencePrefix;
use App\Support\StateMachine\Exceptions\IllegalStateTransition;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\DB;

/**
 * One payment, with its components (§9, §26).
 *
 * @property int $id
 * @property int $business_account_id
 * @property PaymentStatus $status
 * @property PaymentPurpose $purpose
 * @property Money $amount
 * @property Money $revenue
 * @property Money|null $settled_amount
 * @property Money|null $gateway_fee
 * @property Money|null $charge_amount what an international gateway was asked for, when Taka was converted
 * @property string|null $fx_rate Taka per one unit of the charge currency, as quoted
 * @property CarbonImmutable|null $fx_quoted_at
 * @property CarbonImmutable|null $initiated_at
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $failed_at
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $reconciliation_reason
 * @property CarbonImmutable|null $reconciliation_required_at
 * @property CarbonImmutable|null $late_money_waiting_at since when money that came too late waits to be put where it belongs (D146); null once it is, and on a payment left to a person
 * @property GatewayOwnership|null $gateway_ownership whose gateway was paid, frozen when the payment was handed to it; null for a payment recorded before ownership existed
 * @property string|null $funds_destination where the customer's money went (`platform` or `partner`)
 * @property int|null $website_id the Storefront the payment was taken for, frozen with its ownership
 * @property int|null $partner_gateway_configuration_version_id the exact Partner gateway version a Partner-owned payment is verified and reconciled with
 * @property int|null $wallet_part_of_payment_id the online payment this is the wallet part of (D138)
 * @property int|null $wallet_claim_id the wallet reservation a wallet part's money is set aside by (D138)
 * @property-read Payment|null $walletPart
 * @property-read Payment|null $onlinePart
 * @property-read BusinessAccount|null $businessAccount
 * @property-read PartnerGatewayConfigurationVersion|null $partnerGatewayVersion
 */
class Payment extends Model
{
    use HasPublicId, HasReference, HasStateMachine;

    protected $guarded = [];

    /**
     * A website order's online payment that moves tells its storefront
     * (`payment.*`, D41), in the same transaction as the move: the delivery
     * row is written with it and sent after it commits.
     */
    protected static function booted(): void
    {
        static::updated(function (Payment $payment): void {
            if ($payment->wasChanged('status')) {
                app(AnnounceWebsitePayment::class)->handle($payment);
            }
        });
    }

    /**
     * The gateway reference is not secret, but it is not for public payloads
     * either — it identifies the transaction at the provider.
     *
     * @var list<string>
     */
    protected $hidden = ['idempotency_key'];

    protected function casts(): array
    {
        return [
            'status' => PaymentStatus::class,
            'purpose' => PaymentPurpose::class,
            'gateway_ownership' => GatewayOwnership::class,
            'amount' => MoneyCast::class,
            'revenue' => MoneyCast::class,
            'settled_amount' => MoneyCast::class.':settled_currency_code',
            'gateway_fee' => MoneyCast::class.':gateway_fee_currency_code',
            'charge_amount' => MoneyCast::class.':charge_currency_code',
            'fx_quoted_at' => 'immutable_datetime',
            'payer_address_snapshot' => 'array',
            'initiated_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'failed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'reconciliation_required_at' => 'immutable_datetime',
            'late_money_waiting_at' => 'immutable_datetime',
        ];
    }

    public function referencePrefix(): ReferencePrefix
    {
        return ReferencePrefix::Payment;
    }

    /**
     * What the gateway must report for this payment to settle.
     *
     * The Taka amount for a Taka gateway; the quoted foreign figure when an
     * international gateway was asked for the equivalent (D4, amended). The
     * payer's obligation and every posting stay `amount`.
     */
    public function expectedGatewayAmount(): Money
    {
        return $this->charge_amount ?? $this->amount;
    }

    /**
     * A Taka share of this payment, in what the gateway was asked for.
     *
     * The whole payment is exactly the charge. A part is converted at the rate
     * the money was taken at — never today's — and rounded down, so partial
     * refunds can never add up to more than was charged.
     */
    public function gatewayShareOf(Money $base): Money
    {
        if ($this->charge_amount === null) {
            return $base;
        }

        if ($base->equals($this->amount)) {
            return $this->charge_amount;
        }

        $rate = rtrim(rtrim((string) $this->fx_rate, '0'), '.');

        return app(ExchangeRates::class)->shareOf($base, $this->charge_amount->currency, $rate);
    }

    /**
     * @return BelongsTo<BusinessAccount, $this>
     */
    public function businessAccount(): BelongsTo
    {
        return $this->belongsTo(BusinessAccount::class);
    }

    /**
     * Every transaction id this payment was sent to its gateway under, newest
     * first: the current attempt, then each earlier one (EPS takes a new id per
     * attempt). A customer may still pay on an attempt that is no longer the
     * newest, so a return, notification or status check is matched against all.
     *
     * @return list<string>
     */
    public function gatewayAttemptReferences(): array
    {
        $earlier = $this->exists
            ? DB::table('payment_attempt_references')->where('payment_id', $this->id)->orderByDesc('id')->pluck('reference')->all()
            : [];

        return array_values(array_unique(array_filter(
            [$this->gateway_reference, ...$earlier],
            fn ($reference) => is_string($reference) && $reference !== '',
        )));
    }

    /**
     * Whether a gateway names this payment: by Banij's own reference or by any
     * attempt it was sent under.
     */
    public function isNamedBy(?string $reference): bool
    {
        return is_string($reference) && $reference !== ''
            && ($reference === $this->reference || in_array($reference, $this->gatewayAttemptReferences(), true));
    }

    /**
     * Keep an attempt's transaction id for good, before the gateway is called.
     */
    public function rememberAttemptReference(string $reference): void
    {
        DB::table('payment_attempt_references')->insertOrIgnore([
            'payment_id' => $this->id,
            'gateway' => (string) $this->gateway,
            'reference' => $reference,
            'created_at' => now(),
        ]);
    }

    /**
     * Payments sent to a gateway under this transaction id, now or on an earlier attempt.
     *
     * @param  Builder<Payment>  $query
     * @return Builder<Payment>
     */
    public function scopeSentUnder(Builder $query, string $reference): Builder
    {
        return $query->where(fn (Builder $inner) => $inner
            ->where('gateway_reference', $reference)
            ->orWhereIn('id', DB::table('payment_attempt_references')->select('payment_id')->where('reference', $reference)));
    }

    /**
     * Whether the customer paid the Partner's own gateway (D36, Model B).
     *
     * Read from the ownership frozen on the payment, never from the Storefront's
     * current settings. A payment with no ownership is not Partner-owned.
     */
    public function isPartnerOwned(): bool
    {
        return $this->gateway_ownership === GatewayOwnership::Partner;
    }

    /**
     * @return BelongsTo<PartnerGatewayConfigurationVersion, $this>
     */
    public function partnerGatewayVersion(): BelongsTo
    {
        return $this->belongsTo(PartnerGatewayConfigurationVersion::class, 'partner_gateway_configuration_version_id');
    }

    /**
     * @return HasMany<PaymentAllocation, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class)->orderBy('sort_order');
    }

    /**
     * The tax charged, per rate (D19).
     *
     * Alongside the single rolled-up Tax allocation, not instead of it. An
     * invoice reads "VAT 15% on 5,000 — 750" per rate, and a tax return needs
     * the taxable base as well as the tax; neither survives a total.
     *
     * @return HasMany<PaymentTaxLine, $this>
     */
    public function taxLines(): HasMany
    {
        return $this->hasMany(PaymentTaxLine::class)->orderBy('id');
    }

    /**
     * The document issued for this payment (§8.2).
     *
     * One each, enforced by a unique index on `invoices.payment_id`.
     *
     * @return HasOne<Invoice, $this>
     */
    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class);
    }

    /**
     * What the wallet pays of this online payment's purchase, set aside while the
     * payer is at the gateway (D138). Null when it is paid wholly one way.
     *
     * @return HasOne<Payment, $this>
     */
    public function walletPart(): HasOne
    {
        return $this->hasOne(Payment::class, 'wallet_part_of_payment_id');
    }

    /**
     * The online payment this is the wallet part of (D138).
     *
     * @return BelongsTo<Payment, $this>
     */
    public function onlinePart(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'wallet_part_of_payment_id');
    }

    /**
     * Every exchange with a gateway about this payment (§42).
     *
     * @return HasMany<PaymentLog, $this>
     */
    public function logs(): HasMany
    {
        return $this->hasMany(PaymentLog::class)->orderByDesc('id');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function payable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * The amount allocated to one component (§5.1).
     *
     * This is what makes "how much registration fee did we take in March"
     * answerable without unpicking totals.
     */
    public function allocatedTo(AllocationType $type): Money
    {
        $total = Money::zero($this->amount->currency);

        foreach ($this->allocations as $allocation) {
            if ($allocation->type === $type) {
                $total = $total->plus($allocation->amount);
            }
        }

        return $total;
    }

    /**
     * Whether the allocations still add up to the amount charged.
     *
     * Used by reconciliation (§28.1). A payment whose parts no longer sum to its
     * whole means something wrote to one and not the other, and that is worth
     * an alert rather than a silent correction.
     */
    public function allocationsBalance(): bool
    {
        $sum = Money::zero($this->amount->currency);

        foreach ($this->allocations as $allocation) {
            $sum = $allocation->type->isDeduction()
                ? $sum->minus($allocation->amount)
                : $sum->plus($allocation->amount);
        }

        return $sum->equals($this->amount);
    }

    public function isSettled(): bool
    {
        return $this->status->isSettled();
    }

    /**
     * Whether a person may mark this payment paid by hand.
     */
    public function canBeSettledManually(): bool
    {
        return in_array($this->status, PaymentStatus::manuallySettleable(), true);
    }

    /**
     * Move to `Paid` from a status the ordinary state machine will not leave.
     *
     * The single exception to "a failed payment is retried as a new attempt".
     * Does not persist, like {@see HasStateMachine::transitionTo()}; the manual
     * settlement action calls it inside its own transaction and row lock.
     *
     * @throws IllegalStateTransition
     */
    public function transitionToPaidManually(): static
    {
        if (! $this->canBeSettledManually()) {
            throw IllegalStateTransition::between(static::class, $this->status, PaymentStatus::Paid);
        }

        $this->setAttribute('status', PaymentStatus::Paid);

        return $this;
    }

    /**
     * Move to `Paid` as the money that came too late is put where it belongs (D146):
     * into the wallet it was for, or back to who paid it, in the same transaction.
     *
     * Not one of {@see PaymentStatus::transitionsTo()}, as nothing that was closed is
     * revived by it. Does not persist, like {@see HasStateMachine::transitionTo()}.
     *
     * @throws IllegalStateTransition
     */
    public function transitionToPaidLate(): static
    {
        if ($this->status !== PaymentStatus::ReconciliationRequired) {
            throw IllegalStateTransition::between(static::class, $this->status, PaymentStatus::Paid);
        }

        return $this->forceFill([
            'status' => PaymentStatus::Paid,
            'completed_at' => CarbonImmutable::now(),
            'late_money_waiting_at' => null,
        ]);
    }

    /**
     * Open again a payment cancelled with its order, as it was before that, when the
     * cancellation is taken back ({@see ReinstateCancelledOrder}). Nobody had paid it, so
     * no money ever moved. One that was sent to a gateway is `Initiated` again, as its
     * customer may still be there; any other is a draft. Never `Pending` again: some
     * gateways call it that while the customer is only on their page, and it could not be
     * paid again then. Banij still asks the gateway about it ({@see ReconcileGatewayPayments}).
     *
     * Not one of {@see PaymentStatus::transitionsTo()}: no callback, sweep or stray
     * request may revive a payment that ended. Does not persist, like
     * {@see HasStateMachine::transitionTo()}.
     *
     * @throws IllegalStateTransition
     */
    public function reopen(): static
    {
        $as = $this->initiated_at === null ? PaymentStatus::Draft : PaymentStatus::Initiated;

        if ($this->status !== PaymentStatus::Cancelled) {
            throw IllegalStateTransition::between(static::class, $this->status, $as);
        }

        return $this->forceFill(['status' => $as, 'cancelled_at' => null]);
    }

    /**
     * Whether this payment is waiting for somebody to sort it out (§26.4).
     */
    public function needsReconciliation(): bool
    {
        return $this->status->needsReconciliation();
    }

    /**
     * Whether this checkout's deadline has passed (§9).
     *
     * Read from the stamped column, not recalculated from the setting: an
     * applicant told they had until Friday still has until Friday after
     * somebody shortens the window on Wednesday.
     */
    public function isOverdue(?CarbonImmutable $at = null): bool
    {
        return $this->expires_at !== null
            && $this->expires_at->lessThanOrEqualTo($at ?? CarbonImmutable::now());
    }

    /**
     * @param  Builder<Payment>  $query
     * @return Builder<Payment>
     */
    public function scopeSettled(Builder $query): Builder
    {
        return $query->whereIn('status', [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded]);
    }
}
