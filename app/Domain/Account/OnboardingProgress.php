<?php

namespace App\Domain\Account;

use App\Domain\Account\Data\OnboardingFacts;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Enums\OnboardingStep;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Kyc\Models\KycSubmission;

/**
 * Works out where an account is in onboarding (§33.4, D39).
 *
 * §33.4 requires the user to always understand: the current step, which are
 * done, which is pending, what they must do, why they were stopped, what is due
 * to pay, and what happens next. This assembles all of that in one place so the
 * stepper, the dashboard, and any notification say the same thing — a user told
 * two different things about their own application loses trust in both.
 */
class OnboardingProgress
{
    public function __construct(
        protected OnboardingState $state,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(BusinessAccount $account): array
    {
        $status = $account->status;
        $facts = $this->state->facts($account);
        $current = $facts->currentStep();

        return [
            'is_complete' => $account->isActivated(),
            'current_step' => $current->value,
            'steps' => $this->steps($account, $facts, $current),
            'action' => $this->requiredAction($account, $facts, $current),
            'blocked_reason' => $this->blockedReason($account),
            'feedback' => $this->latestFeedback($account),
            // The exact fields a reviewer asked to be fixed, each with its note
            // (D117); empty unless a correction of the application is open.
            'corrections' => $this->awaitsCorrection($account) ? ApplicationFields::describe($account->correction_fields) : [],
            // Submitted and waiting on Banij (D39): what the partner is told, and
            // where their invoice is while they wait.
            'pending' => $this->pending($account, $facts, $current),
            // The package, and how it is paid for, when Banij decided either
            // (D109): shown so the partner knows why they were not asked.
            'package' => $this->package($facts),
            'status' => [
                'value' => $status->value,
                'label' => $status->label(),
                'tone' => $status->tone(),
            ],
        ];
    }

    /**
     * The stepper and the one thing to do next, for the top of every
     * onboarding page (Project Owner, 2026-12-23: "the progress bar will be
     * in the top, and everything will be bottom of that").
     *
     * @return array{steps: array<int, array<string, mixed>>, action: array{label: string, url: string}|null}
     */
    public function outline(BusinessAccount $account): array
    {
        $facts = $this->state->facts($account);
        $current = $facts->currentStep();

        return [
            'steps' => $this->steps($account, $facts, $current),
            'action' => $this->requiredAction($account, $facts, $current),
        ];
    }

    /**
     * Each step with its state.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function steps(BusinessAccount $account, OnboardingFacts $facts, OnboardingStep $current): array
    {
        $steps = [];

        foreach (OnboardingStep::ordered() as $step) {
            $steps[] = [
                'key' => $step->value,
                'label' => $step->label(),
                'position' => $step->position(),
                'state' => $this->stateOf($account, $facts, $step, $current),
            ];
        }

        return $steps;
    }

    /**
     * done | current | blocked | upcoming
     *
     * Each step by its own record, not by where it sits: a step Banij finished
     * ahead of the partner is done even while an earlier one is still open,
     * and a correction reopens only the part sent back. An upcoming step is
     * locked until the ones before it are done.
     *
     * A blocked step is shown in place rather than as an error banner, so the
     * user can see it is their KYC that needs attention and not wonder which
     * part of the process went wrong.
     */
    protected function stateOf(BusinessAccount $account, OnboardingFacts $facts, OnboardingStep $step, OnboardingStep $current): string
    {
        if ($account->isActivated()) {
            return 'done';
        }

        if ($step === $current) {
            return $this->isBlocked($account) ? 'blocked' : 'current';
        }

        return $facts->isDone($step) ? 'done' : 'upcoming';
    }

    protected function isBlocked(BusinessAccount $account): bool
    {
        return in_array($account->status, [
            AccountStatus::KycRejected,
            AccountStatus::KycResubmissionRequired,
        ], true) || $this->awaitsCorrection($account);
    }

    /** A reviewer asked for part of the application to be corrected and it is not resubmitted yet. */
    protected function awaitsCorrection(BusinessAccount $account): bool
    {
        return ! $account->hasSubmittedApplication() && ($account->correction_sections ?? []) !== [];
    }

    /**
     * The single thing the user should do next.
     *
     * One action, never a list. A person part-way through signing up needs to
     * know the next thing to click, not everything still outstanding.
     *
     * Resolved to an address here rather than handed over as a route name: the
     * browser cannot resolve a name, and a name used as a link is a relative
     * path that 404s — which is what every button on the stepper once did.
     *
     * @return array{label: string, url: string}|null
     */
    protected function requiredAction(BusinessAccount $account, OnboardingFacts $facts, OnboardingStep $current): ?array
    {
        if (! $account->status->isOnboarding()) {
            return null;
        }

        [$label, $route] = match ($current) {
            OnboardingStep::Registration, OnboardingStep::Verification => $facts->emailVerified
                ? ['verify_mobile', 'verification.mobile']
                : ['verify_email', 'verification.notice'],

            // Paid outside the platform and its package removed: Banij
            // chooses the next one, so there is nothing to choose here.
            OnboardingStep::Package => $facts->awaitingPackageFromBanij
                ? [null, null]
                : ['choose_package', 'packages.index'],

            // Only a package awaiting payment can be paid for. A package Banij
            // granted without saying how it is paid for waits on Banij.
            OnboardingStep::Payment => $facts->hasPendingSubscription
                ? ['pay', 'checkout.show']
                : [null, null],

            // Nothing to do while the documents are with the reviewers.
            OnboardingStep::Kyc => $facts->kycNeedsCorrection
                ? ['update_kyc', 'kyc.create']
                : ['submit_kyc', 'kyc.create'],

            OnboardingStep::Business => [$this->awaitsCorrection($account) ? 'correct' : 'business', 'onboarding.business.edit'],
            OnboardingStep::Review => ['review', 'onboarding.review.show'],

            // Nothing to do but wait — and saying so is better than showing a
            // button that does nothing.
            OnboardingStep::Approval => [null, null],
        };

        if ($label === null || $route === null) {
            return null;
        }

        return [
            'label' => __("onboarding.actions.{$label}"),
            'url' => route($route, absolute: false),
        ];
    }

    /**
     * Why the account cannot proceed, in the user's own terms.
     */
    protected function blockedReason(BusinessAccount $account): ?string
    {
        return match (true) {
            $account->status === AccountStatus::KycRejected => $this->line('onboarding.blocked.kyc_rejected'),
            $account->status === AccountStatus::KycResubmissionRequired => $this->line('onboarding.blocked.kyc_correction'),
            $account->status === AccountStatus::Suspended => $this->line('onboarding.blocked.suspended'),
            $account->status === AccountStatus::Closed => $this->line('onboarding.blocked.closed'),
            $this->awaitsCorrection($account) => $this->line('onboarding.blocked.correction'),
            default => null,
        };
    }

    /**
     * The reviewer's message to the applicant.
     *
     * Only ever the user-visible field. The internal note lives beside it in the
     * database and must never surface here (§7.3).
     */
    protected function latestFeedback(BusinessAccount $account): ?string
    {
        if ($this->awaitsCorrection($account)) {
            return $account->correction_feedback;
        }

        if (! in_array($account->status, [AccountStatus::KycRejected, AccountStatus::KycResubmissionRequired], true)) {
            return null;
        }

        $submission = KycSubmission::query()
            ->where('business_account_id', $account->id)
            ->orderByDesc('round')
            ->first();

        return $submission?->reviews()->first()?->user_visible_feedback;
    }

    /**
     * Once the application is submitted and the account is not yet active: the
     * "submitted successfully" message with its 24–48 hour estimate, a note when
     * the identity documents are still being reviewed, and the invoice.
     *
     * @return array{heading: string, body: string, note: string|null, invoice_url: string}|null
     */
    protected function pending(BusinessAccount $account, OnboardingFacts $facts, OnboardingStep $current): ?array
    {
        if ($current !== OnboardingStep::Approval || $account->isActivated() || ! $facts->applicationSubmitted) {
            return null;
        }

        return [
            'heading' => $this->line('onboarding.pending.heading'),
            'body' => $this->line('onboarding.pending.body'),
            'note' => $facts->kycApproved ? null : $this->line('onboarding.pending.kyc_in_review'),
            'invoice_url' => route('subscription.invoices.index', absolute: false),
        ];
    }

    /**
     * The package Banij assigned and how it is paid for, or null when the
     * partner chose it themselves (D109).
     *
     * @return array{name: string|null, heading: string, body: string}|null
     */
    protected function package(OnboardingFacts $facts): ?array
    {
        if ($facts->activated || (! $facts->packageAssignedByBanij && ! $facts->paymentWaived)) {
            return null;
        }

        if ($facts->awaitingPackageFromBanij) {
            return [
                'name' => null,
                'heading' => $this->line('onboarding.assigned.choosing_heading'),
                'body' => $this->line('onboarding.assigned.choosing'),
            ];
        }

        $name = $facts->packageName;

        $body = match (true) {
            $facts->paidOutside => 'onboarding.assigned.paid',
            $facts->paymentWaived => 'onboarding.assigned.waived',
            $facts->paid => 'onboarding.assigned.paid',
            $facts->hasPendingSubscription => 'onboarding.assigned.due',
            default => 'onboarding.assigned.awaiting_banij',
        };

        return [
            'name' => $name,
            'heading' => $name === null
                ? $this->line('onboarding.assigned.heading_unnamed')
                : (string) __('onboarding.assigned.heading', ['package' => $name]),
            'body' => $this->line($body),
        ];
    }

    /**
     * Where the partner should be sent: the page of the one thing to do next,
     * or the status page when there is only waiting (D109).
     */
    public function nextUrl(BusinessAccount $account): string
    {
        $facts = $this->state->facts($account);

        return $this->requiredAction($account, $facts, $facts->currentStep())['url']
            ?? route('onboarding.status', absolute: false);
    }

    protected function line(string $key): string
    {
        $line = __($key);

        return is_string($line) ? $line : $key;
    }
}
