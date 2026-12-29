<?php

namespace App\Domain\Account\Actions;

use App\Domain\Account\Data\AccountStatusChange;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\Models\BusinessAccountStatusChange;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Notifications\Account\AccountReopened;
use App\Support\StateMachine\Exceptions\IllegalStateTransition;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Opens a closed partner account again (D148), at the status it was closed
 * from: an active business trades again, one still being set up goes on where
 * it stopped, and one closed while suspended is suspended still.
 */
class ReopenAccount
{
    public function __construct(
        protected ChangeAccountStatus $changeStatus,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @param  string  $reason  the internal record. Required.
     * @param  string|null  $userVisibleNote  what the account holder is told, if anything
     *
     * @throws InvalidArgumentException when no reason is given, or the account is not closed
     * @throws IllegalStateTransition when it could never have been closed from there
     */
    public function handle(
        BusinessAccount $account,
        int $decidedBy,
        string $reason,
        ?string $userVisibleNote = null,
    ): BusinessAccountStatusChange {
        if (trim($reason) === '') {
            throw new InvalidArgumentException(__('account.closure.errors.reason_required'));
        }

        $change = $this->database->transaction(function () use ($account, $decidedBy, $reason, $userVisibleNote) {
            /** @var BusinessAccount $locked */
            $locked = BusinessAccount::query()->lockForUpdate()->findOrFail($account->id);

            if ($locked->status !== AccountStatus::Closed) {
                throw new InvalidArgumentException(__('account.closure.errors.not_closed'));
            }

            $to = $this->statusBeforeClosing($locked);

            $change = $this->changeStatus->reopen($locked, new AccountStatusChange(
                to: $to,
                changedBy: $decidedBy,
                reason: $reason,
                userVisibleNote: $userVisibleNote,
            ));

            $this->audit->handle(new AuditEntry(
                action: 'account.reopened',
                actorId: $decidedBy,
                auditableType: BusinessAccount::class,
                auditableId: $locked->id,
                before: ['status' => AccountStatus::Closed->value],
                after: ['status' => $to->value],
                reason: $reason,
                accountId: $locked->id,
                module: 'account',
                isSensitive: true,
            ));

            $account->setRawAttributes($locked->getAttributes(), sync: true);

            return $change;
        });

        $account->owner?->notify(new AccountReopened($userVisibleNote));

        return $change;
    }

    /**
     * Suspended when no history says, for an account that had traded: staff
     * look at it before it trades again. One that never did starts over.
     */
    protected function statusBeforeClosing(BusinessAccount $account): AccountStatus
    {
        $before = BusinessAccountStatusChange::query()
            ->where('business_account_id', $account->id)
            ->where('to_status', AccountStatus::Closed->value)
            ->latest('id')
            ->first()
            ?->from_status;

        return $before ?? ($account->activated_at === null ? AccountStatus::Registered : AccountStatus::Suspended);
    }
}
