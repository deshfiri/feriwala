<?php

namespace App\Domain\Account\Queries;

use App\Domain\Account\Actions\ActivateAccount;
use App\Domain\Account\Actions\ChangeAccountStatus;
use App\Domain\Account\Actions\EvaluateActivationReadiness;
use App\Domain\Account\ActivationRequirements;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\MobileVerificationRequirement;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Kyc\Enums\KycStatus;
use Illuminate\Database\Eloquent\Builder;

/**
 * Business accounts waiting for an activation decision (§5.1, §44).
 *
 * {@see AccountStatus::ApprovalPending} is the canonical state, maintained by
 * {@see EvaluateActivationReadiness} whenever a requirement moves. This query
 * reads it rather than re-deriving eligibility on every page load.
 *
 * The condition checks below are a **compatibility net**, not the definition.
 * They catch an account that met every requirement before the orchestration
 * existed, or one whose readiness event was lost — without them such an account
 * would sit unreachable, having done everything asked of it. They are expected
 * to match nothing once the orchestration has been running, and
 * {@see ActivationRequirements} remains the authority in both branches: the
 * controller re-checks per row, and
 * {@see ActivateAccount} re-checks again under a row
 * lock, which is what actually decides.
 *
 * Ordering is by `approval_pending_at` — when the account started waiting on us.
 * Ordering by registration would put a business that signed up in March above
 * one that completed everything last week, which inverts the queue exactly where
 * it matters.
 */
class PendingActivationQuery
{
    /**
     * Statuses that are never in this queue, whatever else is true.
     *
     * Every activated status is excluded by `activated_at` rather than by
     * listing the twelve of them — one column that
     * {@see ChangeAccountStatus} sets in one place
     * cannot fall out of step the way a list would.
     */
    public const INELIGIBLE = [
        AccountStatus::Suspended,
        AccountStatus::Closed,
        AccountStatus::TemporarilyDisabled,
    ];

    /**
     * @return Builder<BusinessAccount>
     */
    public function builder(): Builder
    {
        return BusinessAccount::query()
            ->select('business_accounts.*')

            ->whereNull('activated_at')
            ->whereNotIn('status', self::INELIGIBLE)

            ->where(fn (Builder $query) => $query
                // Canonical: at the gate *and* stamped. The stamp is what
                // EvaluateActivationReadiness clears when a requirement is
                // reversed — without it in the condition, an account whose
                // payment was refunded would keep its place in the queue purely
                // because nothing had moved its status yet.
                ->where(fn (Builder $canonical) => $canonical
                    ->where('status', AccountStatus::ApprovalPending)
                    ->whereNotNull('approval_pending_at'))
                ->orWhere(fn (Builder $fallback) => $this->meetsEveryRequirement($fallback)))

            // Nulls last, so an account recovered by the compatibility net sorts
            // after the ones with a real readiness time rather than ahead of
            // them. PostgreSQL puts nulls first on an ascending sort otherwise.
            ->orderByRaw('approval_pending_at asc nulls last')

            // A stable tie-break. Without it two accounts stamped in the same
            // transaction can swap places between pages, and an account can be
            // shown twice or skipped entirely while a reviewer pages through.
            ->orderBy('business_accounts.id');
    }

    /**
     * The §5.1 conditions in SQL.
     *
     * `whereExists` rather than a join throughout: a join against payments would
     * return one row per settled payment, so an account that paid twice would
     * appear twice in the queue.
     *
     * @param  Builder<BusinessAccount>  $query
     */
    protected function meetsEveryRequirement(Builder $query): void
    {
        $query
            // The partner's own "Submit application" (D39), as
            // ActivationRequirements has it: nothing reaches a reviewer before.
            ->whereNotNull('application_submitted_at')
            // Documents sent back after an approval are waiting on the partner
            // (D117), whatever the earlier round says.
            ->whereNotIn('status', [AccountStatus::KycResubmissionRequired->value, AccountStatus::KycRejected->value])
            // Verification is a fact about the owner, not the business — an
            // invited staff member's unverified mobile is nothing to do with
            // whether the business may trade.
            // Mobile only counts while the requirement is on, matching
            // ActivationRequirements::ownerVerified().
            ->whereExists(fn ($owner) => $owner
                ->selectRaw('1')
                ->from('users')
                ->whereColumn('users.id', 'business_accounts.owner_id')
                ->whereNotNull('email_verified_at')
                ->when(
                    app(MobileVerificationRequirement::class)->isRequired(),
                    fn ($verified) => $verified->whereNotNull('mobile_verified_at'),
                ))
            ->whereExists(fn ($kyc) => $kyc
                ->selectRaw('1')
                ->from('kyc_submissions')
                ->whereColumn('kyc_submissions.business_account_id', 'business_accounts.id')
                ->where('status', KycStatus::Approved->value))
            ->whereExists(fn ($payment) => $payment
                ->selectRaw('1')
                ->from('payments')
                ->whereColumn('payments.business_account_id', 'business_accounts.id')
                ->where('purpose', PaymentPurpose::Activation->value)
                // The same statuses as Payment::scopeSettled(), which is not
                // reachable from a plain query builder inside whereExists.
                ->whereIn('status', [
                    PaymentStatus::Paid->value,
                    PaymentStatus::PartiallyRefunded->value,
                ]));
    }
}
