<?php

use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Enums\OnboardingStep;
use App\Domain\Account\OnboardingProgress;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\Models\KycReview;
use App\Domain\Kyc\Models\KycSubmission;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

function progressFor(AccountStatus $status): array
{
    // The funnel belongs to the business, so progress is read from an
    // account rather than from the person signed in. Since D109 the step is
    // read from its records: an account at identity verification or later has
    // paid for its package, and one at payment has chosen it.
    $paidBy = [
        AccountStatus::KycPending, AccountStatus::KycSubmitted, AccountStatus::KycUnderReview,
        AccountStatus::KycResubmissionRequired, AccountStatus::KycRejected, AccountStatus::KycApproved,
        AccountStatus::PaymentVerificationPending, AccountStatus::ApprovalPending,
    ];

    if (in_array($status, $paidBy, true)) {
        return app(OnboardingProgress::class)->for(testPaidOnboardingAccount($status));
    }

    $account = testBusinessAccount($status);

    if ($status === AccountStatus::PaymentPending) {
        testPendingPackageChoice($account);
    }

    return app(OnboardingProgress::class)->for($account);
}

function stateOfStep(array $progress, OnboardingStep $step): string
{
    foreach ($progress['steps'] as $row) {
        if ($row['key'] === $step->value) {
            return $row['state'];
        }
    }

    return 'missing';
}

describe('the stepper (§33.4)', function () {
    it('always shows all eight steps, with no personal details step (D39, D121)', function () {
        expect(collect(progressFor(AccountStatus::Registered)['steps'])->pluck('key')->all())->toBe([
            'registration', 'verification', 'package', 'payment', 'kyc', 'business', 'review', 'approval',
        ]);
    });

    it('marks earlier steps done and later ones upcoming', function () {
        $progress = progressFor(AccountStatus::PaymentPending);

        // Paying comes before identity verification (D39).
        expect(stateOfStep($progress, OnboardingStep::Package))->toBe('done')
            ->and(stateOfStep($progress, OnboardingStep::Payment))->toBe('current')
            ->and(stateOfStep($progress, OnboardingStep::Kyc))->toBe('upcoming')
            ->and(stateOfStep($progress, OnboardingStep::Approval))->toBe('upcoming');
    });

    it('marks everything done once activated', function () {
        $progress = progressFor(AccountStatus::Active);

        expect($progress['is_complete'])->toBeTrue()
            ->and(collect($progress['steps'])->pluck('state')->unique()->all())->toBe(['done']);
    });

    it('collapses the several KYC statuses into one step', function () {
        // A user does not need to know "submitted" from "under review": both
        // mean "we have your documents". Once they are in, the Identity step is
        // done and the business is next, while the review goes on (D39, D121).
        expect(progressFor(AccountStatus::KycPending)['current_step'])->toBe(OnboardingStep::Kyc->value);

        foreach ([AccountStatus::KycSubmitted, AccountStatus::KycUnderReview] as $status) {
            $progress = progressFor($status);

            expect($progress['current_step'])->toBe(OnboardingStep::Business->value)
                ->and(stateOfStep($progress, OnboardingStep::Kyc))->toBe('done');
        }
    });
});

describe('the required action', function () {
    it('names one thing to do, never a list', function () {
        // Someone part-way through signing up needs the next thing to click.
        $action = progressFor(AccountStatus::KycPending)['action'];

        expect($action['label'])->toBe('Verify your identity')
            ->and($action['url'])->toBe(route('kyc.create', absolute: false));
    });

    it('points every action at an address that exists', function () {
        // The browser cannot resolve a route name: handed one as a link, it
        // requests a relative path and 404s — which is what every button on
        // the stepper once did, starting with "Verify your mobile number".
        foreach (AccountStatus::cases() as $status) {
            $action = progressFor($status)['action'];

            if ($action === null) {
                continue;
            }

            expect(Route::getRoutes()->match(Request::create($action['url']))->getName())
                ->not->toBeNull("{$status->value} leads nowhere");
        }

        // Read from the owner, not the status: an unconfirmed mobile asks for it.
        $unverified = testBusinessAccount(AccountStatus::Registered);
        $unverified->owner->forceFill(['mobile_verified_at' => null])->save();

        expect(app(OnboardingProgress::class)->for($unverified->refresh())['action']['url'])
            ->toBe(route('verification.mobile', absolute: false));
    });

    it('changes with the step', function () {
        expect(progressFor(AccountStatus::PackageSelectionPending)['action']['label'])
            ->toBe('Choose your package')
            ->and(progressFor(AccountStatus::PaymentPending)['action']['label'])
            ->toBe('Complete your payment');
    });

    it('offers nothing to do while waiting on a review', function () {
        // Better than a button that does nothing. Documents under review leave
        // the application to fill in meanwhile (D39).
        expect(progressFor(AccountStatus::ApprovalPending)['action'])->toBeNull()
            ->and(progressFor(AccountStatus::KycUnderReview)['action']['label'])->toBe('Set up your business');
    });
});

describe('when something is wrong', function () {
    it('marks the step blocked rather than showing a bare error', function () {
        $progress = progressFor(AccountStatus::KycResubmissionRequired);

        expect(stateOfStep($progress, OnboardingStep::Kyc))->toBe('blocked')
            ->and($progress['blocked_reason'])->toBe('Your identity documents need a correction.');
    });

    it('still offers the way forward', function () {
        expect(progressFor(AccountStatus::KycResubmissionRequired)['action']['label'])
            ->toBe('Update your identity documents');
    });

    it('explains a suspension without offering an action', function () {
        $progress = progressFor(AccountStatus::Suspended);

        expect($progress['blocked_reason'])->toContain('suspended')
            ->and($progress['action'])->toBeNull();
    });
});

describe('reviewer feedback', function () {
    it('shows the applicant-facing message', function () {
        $account = testPaidOnboardingAccount(AccountStatus::KycResubmissionRequired);

        $submission = KycSubmission::create([
            'business_account_id' => $account->id,
            'status' => KycStatus::ResubmissionRequired,
            'round' => 1,
        ]);

        KycReview::create([
            'kyc_submission_id' => $submission->id,
            'from_status' => KycStatus::UnderReview,
            'to_status' => KycStatus::ResubmissionRequired,
            'user_visible_feedback' => 'Please upload a clearer photo of your NID.',
            'internal_note' => 'Third attempt — escalate to fraud.',
        ]);

        $progress = app(OnboardingProgress::class)->for($account);

        expect($progress['feedback'])->toBe('Please upload a clearer photo of your NID.');
    });

    it('never leaks the internal note', function () {
        // §7.3: the private note and the applicant's message are different
        // things and must stay that way all the way to the screen.
        $account = testBusinessAccount(AccountStatus::KycResubmissionRequired);

        $submission = KycSubmission::create([
            'business_account_id' => $account->id,
            'status' => KycStatus::ResubmissionRequired,
            'round' => 1,
        ]);

        KycReview::create([
            'kyc_submission_id' => $submission->id,
            'from_status' => KycStatus::UnderReview,
            'to_status' => KycStatus::ResubmissionRequired,
            'user_visible_feedback' => 'Please upload a clearer photo.',
            'internal_note' => 'Suspected forgery — do not tell the applicant.',
        ]);

        $serialised = json_encode(app(OnboardingProgress::class)->for($account));

        expect($serialised)->not->toContain('Suspected forgery')
            ->and($serialised)->not->toContain('do not tell');
    });

    it('shows no feedback when nothing is wrong', function () {
        expect(progressFor(AccountStatus::KycUnderReview)['feedback'])->toBeNull();
    });
});

it('reports the account status for display', function () {
    $progress = progressFor(AccountStatus::KycUnderReview);

    expect($progress['status'])->toBe([
        'value' => 'kyc_under_review',
        'label' => 'KYC under review',
        'tone' => 'info',
    ]);
});
