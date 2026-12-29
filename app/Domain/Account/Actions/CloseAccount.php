<?php

namespace App\Domain\Account\Actions;

use App\Domain\Account\Data\AccountStatusChange;
use App\Domain\Account\Data\UnsettledItem;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\Models\BusinessAccountStatusChange;
use App\Domain\Account\Queries\PartnerSettlement;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Notifications\Account\AccountClosed;
use App\Support\StateMachine\Exceptions\IllegalStateTransition;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Closes a partner's account (D18, D148): the owner and their team keep only the
 * screen that says so and support, the app and the partner's websites stop.
 *
 * Nothing is deleted or changed besides the status. Orders, payments, wallet,
 * documents and history stay as they are, and {@see ReopenAccount} puts the
 * account back where it was.
 *
 * Only once everything between Banij and the partner is settled
 * ({@see PartnerSettlement}), whoever asks and from wherever.
 */
class CloseAccount
{
    public function __construct(
        protected ChangeAccountStatus $changeStatus,
        protected PartnerSettlement $settlement,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @param  string  $reason  the internal record. Required.
     * @param  string|null  $userVisibleNote  what the account holder is told, if anything
     *
     * @throws InvalidArgumentException when no reason is given or something is not settled yet
     * @throws IllegalStateTransition when it is already closed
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

            if ($locked->status === AccountStatus::Closed) {
                throw new InvalidArgumentException(__('account.closure.errors.already_closed'));
            }

            $unsettled = $this->settlement->unsettled($locked);

            if ($unsettled !== []) {
                throw new InvalidArgumentException(__('account.closure.errors.not_settled', ['items' => UnsettledItem::sentence($unsettled)]));
            }

            $from = $locked->status;

            $change = $this->changeStatus->handle($locked, new AccountStatusChange(
                to: AccountStatus::Closed,
                changedBy: $decidedBy,
                reason: $reason,
                userVisibleNote: $userVisibleNote,
            ));

            $this->audit->handle(new AuditEntry(
                action: 'account.closed',
                actorId: $decidedBy,
                auditableType: BusinessAccount::class,
                auditableId: $locked->id,
                before: ['status' => $from->value],
                after: ['status' => AccountStatus::Closed->value],
                reason: $reason,
                accountId: $locked->id,
                module: 'account',
                isSensitive: true,
            ));

            $account->setRawAttributes($locked->getAttributes(), sync: true);

            return $change;
        });

        $account->owner?->notify(new AccountClosed($userVisibleNote));

        return $change;
    }
}
