<?php

namespace App\Domain\Kyc\Actions;

use App\Domain\Account\Actions\ChangeAccountStatus;
use App\Domain\Account\Actions\ChangeSuspensionEnd;
use App\Domain\Account\Actions\SuspendAccount;
use App\Domain\Account\Data\AccountStatusChange;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Kyc\Enums\KycConsequence;
use App\Domain\Kyc\KycDeadlines;
use App\Domain\Kyc\Models\KycDeadlineEvent;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Notification\Enums\SmsEvent;
use App\Domain\Notification\SmsEventSwitch;
use App\Integrations\Sms\Contracts\SmsProvider;
use App\Integrations\Sms\Data\SmsMessage;
use App\Notifications\Kyc\KycDeadlineMissed;
use App\Support\Localization\Locale;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\DatabaseManager;
use Illuminate\Log\LogManager;
use Throwable;

/**
 * Applies the consequences of one missed KYC deadline (§7.4).
 *
 * §7.4 lists four: activation stays blocked, an active account may be
 * restricted, notifications may be sent, and the action is recorded in the audit
 * log. The first needs no action — an unactivated account is already blocked,
 * and *that is the point*: the deadline does not push it backwards, it stops the
 * clock running in the applicant's favour.
 *
 * Restricting an active account is the only destructive step, and only happens
 * when an administrator has turned it on. §7.4 offers it rather than requiring
 * it, and the safe reading of "may" is not to do it by default.
 *
 * Idempotent through {@see KycDeadlineEvent::claim()}, not through a flag. The
 * claim is an insert against a unique index, so two workers reaching the same
 * overdue round — a scheduler retry overlapping a slow first attempt — resolve
 * at the database rather than on which read the row first. Only the winner
 * notifies, so a retry can never produce a second SMS or a second audit entry.
 */
class EnforceKycDeadline
{
    public function __construct(
        protected KycDeadlines $deadlines,
        protected ChangeAccountStatus $changeStatus,
        protected SuspendAccount $suspendAccount,
        protected ChangeSuspensionEnd $changeSuspensionEnd,
        protected RecordAuditLog $audit,
        protected SmsProvider $sms,
        protected Translator $translator,
        protected DatabaseManager $database,
        protected LogManager $log,
        protected SmsEventSwitch $smsEvents,
    ) {}

    /**
     * @return bool whether this round was acted on
     */
    public function handle(KycSubmission $submission): bool
    {
        $restricted = $this->database->transaction(function () use ($submission) {
            /** @var KycSubmission|null $locked */
            $locked = KycSubmission::query()->lockForUpdate()->find($submission->id);

            if ($locked === null || ! $locked->isOverdue()) {
                return null;
            }

            // The claim comes first and decides everything after it.
            $claim = KycDeadlineEvent::claim($locked, KycDeadlineEvent::ENFORCED, [
                'deadline_at' => $locked->deadline_at,
            ]);

            if ($claim === null) {
                return null;
            }

            $account = $locked->businessAccount;
            $restricted = false;

            /*
             * A re-verification case carries its own consequences (§7.4), and
             * they win over the global setting: a member of staff who chose
             * what this particular case should cost has already answered the
             * question the setting exists to answer by default.
             *
             * Suspension is not done here. It goes through `SuspendAccount`
             * after this transaction commits — see below.
             */
            $suspends = $locked->imposes(KycConsequence::SuspendAfterDeadline);
            $hasOwnConsequences = $locked->isReverification() && $locked->consequences() !== [];

            if ($account !== null
                && $account->isActivated()
                && ! $suspends
                && ! $hasOwnConsequences
                && $this->deadlines->restrictsActiveAccounts()
                && $account->canTransitionTo(AccountStatus::TemporarilyRestricted)) {
                $this->changeStatus->handle($account, AccountStatusChange::automatic(
                    AccountStatus::TemporarilyRestricted,
                    'The KYC deadline passed without the requested documents.',
                ));

                $restricted = true;
                $claim->forceFill(['account_restricted' => true])->saveQuietly();
            }

            $this->audit->handle(new AuditEntry(
                action: 'kyc.deadline_missed',
                // No actor: a scheduled sweep did this, not a person, and
                // naming one would be a lie an investigation could act on.
                actorType: 'system',
                auditableType: KycSubmission::class,
                auditableId: $locked->id,
                after: [
                    'deadline_at' => $locked->deadline_at?->toIso8601String(),
                    'account_restricted' => $restricted,
                    'consequences' => array_map(
                        fn (KycConsequence $consequence) => $consequence->value,
                        $locked->consequences(),
                    ),
                ],
                reason: 'KYC deadline passed (§7.4).',
                accountId: $account?->id,
                module: 'kyc',
            ));

            /*
             * The consequences that block new activity — orders, publishing,
             * withdrawals — need nothing done to them here. They are read
             * live from the round by {@see KycRestrictions}, so they started
             * biting the moment it opened and stop the moment it closes. A
             * flag set here would be a second copy of the same truth, free to
             * drift from it.
             */
            $locked->forceFill(['consequences_applied_at' => now()])->saveQuietly();

            return ['restricted' => $restricted, 'suspends' => $suspends && $account !== null];
        });

        if ($restricted === null) {
            return false;
        }

        /*
         * Suspension after the deadline, through the **same** action a member
         * of staff uses (§7.4). Not a second status path: `SuspendAccount`
         * brings the row lock, the sanctioned status transition, the history
         * row, the sensitive audit entry and the account holder's
         * notification with it, and a sweep that wrote its own would be a
         * suspension an investigation could not tell from a manual one.
         *
         * After the transaction rather than inside it, deliberately.
         * `SuspendAccount` notifies once its own transaction commits; nesting
         * it here would fire that notification while this transaction could
         * still roll back, telling a business it had been suspended when it
         * had not. The claim above has already committed, so this runs once.
         */
        if ($restricted['suspends']) {
            $this->suspend($submission);
        }

        $this->notify($submission, $restricted['restricted'] || $restricted['suspends']);

        return true;
    }

    /**
     * Suspend the account whose re-verification deadline has passed.
     *
     * Never allowed to undo the claim or the audit entry: the deadline passed
     * whether or not this succeeded, and an account that escapes suspension
     * because of a transient failure is visible in the audit trail and can be
     * suspended by hand. Losing the record of the missed deadline would not
     * be.
     */
    protected function suspend(KycSubmission $submission): void
    {
        $account = $submission->businessAccount?->fresh();

        if ($account === null) {
            return;
        }

        $reason = 'The KYC re-verification deadline passed without the requested documents (§7.4).';

        // Suspended for a period already (D149): it no longer ends by itself,
        // or the time running out would undo what this deadline asks for.
        $isTimed = $account->suspensionEndsAt() !== null;

        if (! $isTimed && ! $account->canTransitionTo(AccountStatus::Suspended)) {
            return;
        }

        try {
            if ($isTimed) {
                $this->changeSuspensionEnd->handle($account, null, null, $reason);

                return;
            }

            $this->suspendAccount->handle(
                account: $account,
                // No person decided this; the deadline did. `SuspendAccount`
                // takes a nullable actor for exactly this case.
                decidedBy: null,
                reason: $reason,
                userVisibleNote: __('Your account has been suspended because the verification we asked for was not completed in time.'),
            );
        } catch (Throwable $throwable) {
            $this->log->channel('daily')->error('Could not suspend an account after a missed KYC deadline', [
                'submission' => $submission->public_id,
                'business_account' => $account->id,
                'error' => $throwable->getMessage(),
            ]);
        }
    }

    /**
     * Tell the owner on every channel §7.4 and D20 name.
     *
     * The dashboard entry and the mail both go through the notification, which
     * declares `database` and `mail`; the SMS is separate because it is a paid
     * channel with its own failure mode.
     *
     * After the transaction, and never allowed to undo it: the deadline passed
     * whether or not a text got through, and rolling back a recorded status
     * change because an SMS gateway was down would leave the account in a state
     * contradicting its own audit entry.
     */
    protected function notify(KycSubmission $submission, bool $restricted): void
    {
        $owner = $submission->businessAccount?->owner;

        if ($owner === null) {
            return;
        }

        $owner->notify(new KycDeadlineMissed($restricted));

        // Sent straight to the provider rather than through the queued channel,
        // so the per-event switch is asked here instead of at delivery.
        if (blank($owner->mobile) || ! $this->smsEvents->isEnabledFor(SmsEvent::KycDeadlineMissed->value)) {
            return;
        }

        try {
            $locale = Locale::parse($owner->locale);

            $this->sms->send(new SmsMessage(
                to: (string) $owner->mobile,
                body: $this->translator->get('sms.templates.kyc_deadline_missed', [], $locale->value),
                locale: $locale,
                event: SmsEvent::KycDeadlineMissed->value,
                userId: $owner->id,
            ));
        } catch (Throwable) {
            // The dashboard entry and the mail have gone, and the audit entry is
            // written. A failed text is not a reason to lose any of them.
        }
    }
}
