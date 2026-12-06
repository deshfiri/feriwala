<?php

namespace App\Domain\Access\Actions;

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Access\Enums\StaffChange;
use App\Domain\Access\Enums\StaffChangeRequestStatus;
use App\Domain\Access\Enums\StaffDecision;
use App\Domain\Access\Models\StaffChangeRequest;
use App\Domain\Access\StaffAuthority;
use App\Domain\Account\Actions\ChangeIdentityAccess;
use App\Domain\Account\Enums\UserStatus;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Models\User;
use App\Notifications\Access\StaffChangeDecided;
use App\Notifications\Access\StaffChangeRequested;
use App\Notifications\Access\StaffChangeWithdrawn;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * One Super Admin asking to suspend, close or re-role another, and that
 * person's answer.
 *
 * Nothing about the subject's login changes until they approve. Approving
 * carries the change out in the same transaction, through the same Actions a
 * direct change uses ({@see ChangeIdentityAccess}, {@see AssignPlatformRole}),
 * so every guard they hold -- the last active Super Admin above all -- still
 * applies at that moment, not only when the request was made. If any refuses,
 * the whole approval rolls back and the request stays open.
 *
 * Only the subject decides, only the requester withdraws, and the requester
 * must still be an active Super Admin when the change is carried out.
 * Re-authentication before approving is the route's: it sits behind
 * `RequirePassword`.
 */
class ManageStaffChangeRequest
{
    public function __construct(
        protected StaffAuthority $authority,
        protected ChangeIdentityAccess $identityAccess,
        protected AssignPlatformRole $assignRole,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @param  list<string>|null  $roles  every role the subject should hold afterward, for a role change
     */
    public function request(User $requester, User $subject, StaffChange $change, string $reason, ?array $roles = null): StaffChangeRequest
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A reason is required and is recorded against this request.');
        }

        if (! $change->canBeRequested()) {
            throw new InvalidArgumentException('This change does not need approval.');
        }

        if ($this->authority->decide($requester, $subject, $change) !== StaffDecision::NeedsApproval) {
            throw new InvalidArgumentException(
                $this->authority->refusal($requester, $subject, $change) ?? 'This change does not need approval; make it directly.'
            );
        }

        if ($change === StaffChange::ChangeRoles) {
            if ($roles === null || $roles === []) {
                throw new InvalidArgumentException('A platform staff member needs at least one role.');
            }
        } else {
            $roles = null;
        }

        if ($change !== StaffChange::ChangeRoles || ! in_array(PlatformRole::SuperAdmin->value, $roles, true)) {
            // Refused now rather than after the subject has said yes to it.
            $this->authority->assertNotLastActiveSuperAdmin($subject);
        }

        $request = $this->database->transaction(function () use ($requester, $subject, $change, $reason, $roles) {
            $this->expireLapsed($subject, $change);

            if (StaffChangeRequest::query()->where('subject_id', $subject->id)->where('change', $change->value)->open()->exists()) {
                throw new InvalidArgumentException('A request for this change is already waiting for an answer.');
            }

            $request = StaffChangeRequest::create([
                'requester_id' => $requester->id,
                'subject_id' => $subject->id,
                'change' => $change,
                'roles' => $roles,
                'reason' => $reason,
                'expires_at' => now()->addDays(StaffChangeRequest::EXPIRES_AFTER_DAYS),
            ]);

            $this->record('access.change_requested', $request, $requester, $reason);

            return $request;
        });

        $subject->notify(new StaffChangeRequested($request, $requester));

        return $request;
    }

    /**
     * The subject approves, and the change is made.
     */
    public function approve(StaffChangeRequest $request, User $approver, ?string $note = null): void
    {
        $decided = $this->database->transaction(function () use ($request, $approver, $note) {
            $locked = $this->lockOpen($request);

            if ($locked->subject_id !== $approver->id) {
                throw new InvalidArgumentException('Only the person this request is about can approve it.');
            }

            /** @var User $requester */
            $requester = $locked->requester()->firstOrFail();
            /** @var User $subject */
            $subject = $locked->subject()->firstOrFail();

            if (! $this->authority->isSuperAdmin($requester) || $requester->identity_status !== UserStatus::Active) {
                throw new InvalidArgumentException('The Super Admin who asked can no longer make this change.');
            }

            $locked->transitionTo(StaffChangeRequestStatus::Approved);
            $locked->forceFill(['decided_at' => now(), 'decision_note' => $note])->save();

            match ($locked->change) {
                StaffChange::Suspend => $this->identityAccess->suspend($subject, $requester, $locked->reason, $locked),
                StaffChange::Deactivate => $this->identityAccess->deactivate($subject, $requester, $locked->reason, $locked),
                StaffChange::ChangeRoles => $this->assignRole->handle($subject, $requester, $locked->roles ?? [], $locked->reason, $locked),
                default => throw new InvalidArgumentException('This change does not need approval.'),
            };

            $this->record('access.change_approved', $locked, $approver, $note);

            return $locked;
        });

        $decided->requester->notify(new StaffChangeDecided($decided));
    }

    /**
     * The subject says no. Nothing about their login changes.
     */
    public function reject(StaffChangeRequest $request, User $approver, string $note): void
    {
        if (trim($note) === '') {
            throw new InvalidArgumentException('Say why, so the Super Admin who asked knows.');
        }

        $decided = $this->database->transaction(function () use ($request, $approver, $note) {
            $locked = $this->lockOpen($request);

            if ($locked->subject_id !== $approver->id) {
                throw new InvalidArgumentException('Only the person this request is about can reject it.');
            }

            $locked->transitionTo(StaffChangeRequestStatus::Rejected);
            $locked->forceFill(['decided_at' => now(), 'decision_note' => $note])->save();

            $this->record('access.change_rejected', $locked, $approver, $note);

            return $locked;
        });

        $decided->requester->notify(new StaffChangeDecided($decided));
    }

    /**
     * The requester takes it back before it is decided.
     */
    public function withdraw(StaffChangeRequest $request, User $requester, string $reason): void
    {
        $withdrawn = $this->database->transaction(function () use ($request, $requester, $reason) {
            $locked = $this->lockOpen($request);

            if ($locked->requester_id !== $requester->id) {
                throw new InvalidArgumentException('Only the Super Admin who asked can withdraw this request.');
            }

            $locked->transitionTo(StaffChangeRequestStatus::Withdrawn);
            $locked->forceFill(['decided_at' => now(), 'decision_note' => $reason])->save();

            $this->record('access.change_withdrawn', $locked, $requester, $reason);

            return $locked;
        });

        $withdrawn->subject->notify(new StaffChangeWithdrawn($withdrawn));
    }

    protected function lockOpen(StaffChangeRequest $request): StaffChangeRequest
    {
        /** @var StaffChangeRequest $locked */
        $locked = StaffChangeRequest::query()->lockForUpdate()->findOrFail($request->id);

        if (! $locked->isOpen()) {
            throw new InvalidArgumentException('This request has already been decided or has expired.');
        }

        return $locked;
    }

    protected function expireLapsed(User $subject, StaffChange $change): void
    {
        StaffChangeRequest::query()
            ->where('subject_id', $subject->id)
            ->where('change', $change->value)
            ->where('status', StaffChangeRequestStatus::Pending->value)
            ->where('expires_at', '<=', now())
            ->lockForUpdate()
            ->get()
            ->each(fn (StaffChangeRequest $lapsed) => $lapsed->transitionTo(StaffChangeRequestStatus::Expired)->save());
    }

    protected function record(string $action, StaffChangeRequest $request, User $actor, ?string $reason): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $actor->id,
            auditableType: User::class,
            auditableId: $request->subject_id,
            after: array_filter([
                'request' => $request->public_id,
                'change' => $request->change->value,
                'roles' => $request->roles,
                'requested_by' => $request->requester_id,
                'status' => $request->status->value,
            ], fn (mixed $value) => $value !== null),
            reason: $reason,
            module: 'access',
            isSensitive: true,
        ));
    }
}
