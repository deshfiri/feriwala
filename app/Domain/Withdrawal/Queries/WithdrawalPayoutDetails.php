<?php

namespace App\Domain\Withdrawal\Queries;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Payout\Enums\BankAccountType;
use App\Domain\Payout\Models\PayoutMethod;
use App\Domain\Withdrawal\Enums\AccountWithdrawalStatus;
use App\Domain\Withdrawal\Models\AccountWithdrawal;
use App\Models\User;

/**
 * The full account a withdrawal is paid to: what staff need to make the
 * transfer -- holder name, full account number, account type, bank, branch,
 * district and routing number (or the full bKash / Nagad number).
 *
 * Shown only while the money is being paid (Approved or Processing), only to
 * staff who may release payments, and every look is written to the audit log
 * (who, which withdrawal, when; never the number itself). The account is read
 * from the payout method the partner chose, and only while it is still the
 * same account the withdrawal recorded: one edited or replaced since is
 * refused, so money never goes where the partner did not ask.
 */
class WithdrawalPayoutDetails
{
    public const OPEN = [AccountWithdrawalStatus::Approved, AccountWithdrawalStatus::Processing];

    public function __construct(protected RecordAuditLog $audit) {}

    /**
     * Null when it may not be shown now, or the account changed since.
     *
     * @return array{type: string, type_label: string, account_holder_name: string|null, account_number: string, account_type: string|null, bank_name: string|null, branch_name: string|null, district: string|null, routing_number: string|null}|null
     */
    public function handle(AccountWithdrawal $withdrawal, User $actor): ?array
    {
        if (! in_array($withdrawal->status, self::OPEN, true)) {
            return null;
        }

        /** @var PayoutMethod|null $method */
        $method = PayoutMethod::query()->with(['bank', 'branch'])->find($withdrawal->payout_method_id);
        $snapshot = $withdrawal->payout_snapshot;
        $details = $method?->details;

        // Still the account the withdrawal was asked to: same method, same last four digits.
        if ($method === null || ! is_array($details)
            || ($snapshot['payout_method_id'] ?? null) !== $method->public_id
            || ($snapshot['masked_number'] ?? null) !== $method->maskedNumber()) {
            return null;
        }

        $number = is_scalar($details['account_number'] ?? null) ? (string) $details['account_number'] : '';

        if ($number === '') {
            return null;
        }

        $this->audit->handle(new AuditEntry(
            action: 'account_withdrawal.payout_details_viewed',
            actorId: $actor->id,
            auditableType: AccountWithdrawal::class,
            auditableId: $withdrawal->id,
            // Which withdrawal was looked at; never the account it holds.
            after: ['reference' => $withdrawal->reference],
            accountId: $withdrawal->business_account_id,
            module: 'withdrawal',
            isSensitive: true,
        ));

        $accountType = is_string($details['account_type'] ?? null) ? BankAccountType::tryFrom($details['account_type']) : null;

        return [
            'type' => $method->type->value,
            'type_label' => $method->type->label(),
            'account_holder_name' => is_scalar($details['account_holder_name'] ?? null) ? (string) $details['account_holder_name'] : null,
            'account_number' => $number,
            'account_type' => $accountType === null ? null : ucfirst($accountType->value),
            'bank_name' => $method->bank?->name,
            'branch_name' => $method->branch?->name,
            'district' => $method->branch?->district_source_name,
            'routing_number' => $method->branch?->routing_number,
        ];
    }
}
