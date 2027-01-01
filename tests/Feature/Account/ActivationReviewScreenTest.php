<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Actions\EvaluateActivationReadiness;
use App\Domain\Account\Enums\AccountRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Kyc\Actions\PublishKycBatchVersion;
use App\Domain\Kyc\Actions\SaveKycBatchStructure;
use App\Domain\Kyc\Batch\PartnerKycRound;
use App\Domain\Kyc\Enums\KycAudience;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\IdentityDocuments;
use App\Domain\Kyc\KycDocumentStore;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycSubmission;
use App\Models\User;
use App\Notifications\Account\AccountSuspended;
use App\Notifications\Account\ApplicationCorrectionRequested;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Notification::fake();

    $this->seed(RolesAndPermissionsSeeder::class);

    $this->approver = testPlatformStaff(PlatformRole::Admin);
});

describe('the queue', function () {
    it('is closed to a role without the account permission', function () {
        $this->actingAs(User::factory()->withBusinessAccount()->create())
            ->get(route('admin.activations.index'))
            ->assertForbidden();
    });

    it('lists ready accounts, longest wait first', function () {
        $waitingLongest = testAccountReadyForActivation(readyDaysAgo: 9);
        testAccountReadyForActivation(readyDaysAgo: 1);

        $this->actingAs($this->approver)
            ->get(route('admin.activations.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/activations/index')
                ->has('accounts.data', 2)
                ->where('accounts.data.0.id', $waitingLongest->public_id)
                ->where('accounts.data.0.waiting_days', 9),
            );
    });

    it('sorts by readiness, not by registration date', function () {
        // Someone who registered months ago but finished paying today has been
        // waiting on us for a day. Sorting by registration inverts the queue
        // exactly where it matters.
        $recentSignupWaitingLongest = testAccountReadyForActivation(readyDaysAgo: 9);
        $recentSignupWaitingLongest->forceFill(['created_at' => now()->subDay()])->save();

        $oldSignupReadyToday = testAccountReadyForActivation(readyDaysAgo: 0);
        $oldSignupReadyToday->forceFill(['created_at' => now()->subMonths(6)])->save();

        $this->actingAs($this->approver)
            ->get(route('admin.activations.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('accounts.data.0.id', $recentSignupWaitingLongest->public_id),
            );
    });

    it('never lists an account twice, however many times it paid', function () {
        // A join against payments would return one row per settled payment.
        $account = testAccountReadyForActivation();

        Payment::create([
            'business_account_id' => $account->id,
            'purpose' => PaymentPurpose::Activation,
            'status' => PaymentStatus::Paid,
            'amount' => Money::fromDecimal('6000.00', Currency::BDT),
            'currency_code' => 'BDT',
            'completed_at' => now(),
        ]);

        $this->actingAs($this->approver)
            ->get(route('admin.activations.index'))
            ->assertInertia(fn (Assert $page) => $page->has('accounts.data', 1));
    });

    it('drops an account whose requirement was reversed', function () {
        // Reversal runs through the same orchestration that put it there — the
        // queue reads state, it does not re-derive eligibility per request.
        $account = testAccountReadyForActivation();

        Payment::where('business_account_id', $account->id)
            ->update(['status' => PaymentStatus::Refunded]);

        app(EvaluateActivationReadiness::class)->handle($account);

        $this->actingAs($this->approver)
            ->get(route('admin.activations.index'))
            ->assertInertia(fn (Assert $page) => $page->has('accounts.data', 0));
    });

    it('picks up an account that met everything before the orchestration existed', function () {
        // The compatibility net. Without it an account that did everything asked
        // of it sits unreachable because no event ever stamped it.
        $account = testAccountReadyForActivation();
        $account->forceFill([
            'status' => AccountStatus::PaymentVerificationPending,
            'approval_pending_at' => null,
        ])->save();

        $this->actingAs($this->approver)
            ->get(route('admin.activations.index'))
            ->assertInertia(fn (Assert $page) => $page->has('accounts.data', 1));
    });

    it('leaves out an account with an outstanding requirement', function () {
        // "Pending" looks like success on a gateway redirect and is not.
        $account = testBusinessAccount(AccountStatus::PaymentVerificationPending);

        KycSubmission::create([
            'business_account_id' => $account->id,
            'status' => KycStatus::Approved,
            'round' => 1,
        ]);

        Payment::create([
            'business_account_id' => $account->id,
            'purpose' => PaymentPurpose::Activation,
            'status' => PaymentStatus::Pending,
            'amount' => Money::fromDecimal('6000.00', Currency::BDT),
            'currency_code' => 'BDT',
        ]);

        $this->actingAs($this->approver)
            ->get(route('admin.activations.index'))
            ->assertInertia(fn (Assert $page) => $page->has('accounts.data', 0));
    });

    it('leaves out an account that is not fully verified', function () {
        $account = testAccountReadyForActivation();
        $account->forceFill([
            'status' => AccountStatus::PaymentVerificationPending,
            'approval_pending_at' => null,
        ])->save();
        $account->owner->forceFill(['mobile_verified_at' => null])->save();

        $this->actingAs($this->approver)
            ->get(route('admin.activations.index'))
            ->assertInertia(fn (Assert $page) => $page->has('accounts.data', 0));
    });

    it('leaves out every ineligible status', function () {
        foreach ([
            AccountStatus::Suspended,
            AccountStatus::Closed,
            AccountStatus::TemporarilyDisabled,
        ] as $status) {
            testAccountReadyForActivation()->forceFill(['status' => $status])->save();
        }

        // And an activated account, excluded by activated_at rather than by
        // listing the twelve post-activation statuses.
        testAccountReadyForActivation()->forceFill([
            'status' => AccountStatus::Active,
            'activated_at' => now(),
        ])->save();

        $this->actingAs($this->approver)
            ->get(route('admin.activations.index'))
            ->assertInertia(fn (Assert $page) => $page->has('accounts.data', 0));
    });

    it('offers the navigation entry to someone who may see accounts', function () {
        $this->actingAs($this->approver)
            ->get(route('admin.activations.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('permissions', fn (Assert $permissions) => $permissions
                    ->where('account.view', true)
                    ->etc()),
            );
    });

    it('ignores a sort column that is not on the whitelist', function () {
        $waitingLongest = testAccountReadyForActivation(readyDaysAgo: 9);
        testAccountReadyForActivation(readyDaysAgo: 1);

        $this->actingAs($this->approver)
            ->get(route('admin.activations.index', ['sort' => 'password', 'direction' => 'desc']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('accounts.data.0.id', $waitingLongest->public_id),
            );
    });
});

describe('the account page', function () {
    it('shows each condition with the evidence behind it', function () {
        $account = testAccountReadyForActivation();

        $this->actingAs($this->approver)
            ->get(route('admin.activations.show', $account))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/activations/show')
                ->has('conditions', 4)
                ->where('conditions.3.key', 'application')
                ->where('conditions.3.met', true)
                // Each card says its answer in a word or two (D120).
                ->where('conditions.0.state', 'verified')
                ->where('conditions.1.state', 'approved')
                ->where('conditions.2.state', 'paid')
                ->where('conditions.3.state', 'submitted')
                ->where('account.is_ready', true)
                ->where('account.unmet', [])
                ->where('account.can_approve', true)
                ->where('account.can_suspend', true),
            );
    });

    it('counts a payment Banij recorded by hand as met, and says how it was settled', function () {
        // The package was assigned by hand and the partner had paid Banij
        // outside the platform (D109): no online payment exists.
        $account = testAccountReadyForActivation();
        Payment::query()->where('business_account_id', $account->id)->delete();
        $account->forceFill([
            'activation_payment_waived_at' => now(),
            'activation_payment_waived_by' => $this->approver->id,
            'activation_payment_waiver_reason' => 'Paid outside the platform: bKash to the office',
        ])->save();

        $this->actingAs($this->approver)
            ->get(route('admin.activations.show', $account))
            ->assertInertia(fn (Assert $page) => $page
                ->where('conditions.2.key', 'payment')
                ->where('conditions.2.met', true)
                ->where('conditions.2.detail', 'Paid to Banij outside the platform, recorded by '.$this->approver->name)
                ->where('conditions.2.state', 'paid_outside')
                ->where('account.is_ready', true),
            );

        // Waived outright reads as a waiver.
        $account->forceFill(['activation_payment_waiver_reason' => 'Launch offer'])->save();

        $this->actingAs($this->approver)
            ->get(route('admin.activations.show', $account))
            ->assertInertia(fn (Assert $page) => $page
                ->where('conditions.2.met', true)
                ->where('conditions.2.detail', 'Waived by Banij, recorded by '.$this->approver->name)
                ->where('conditions.2.state', 'waived'));
    });

    it('names every unmet condition, not just the first', function () {
        // Nothing done: unverified, no KYC, no payment, no submitted
        // application (D39). All four must be reported so an administrator
        // fixes them at once rather than being refused four times.
        $account = testBusinessAccount(AccountStatus::ApprovalPending);
        $account->owner->forceFill(['email_verified_at' => null, 'mobile_verified_at' => null])->save();

        $this->actingAs($this->approver)
            ->get(route('admin.activations.show', $account))
            ->assertInertia(fn (Assert $page) => $page
                ->where('account.is_ready', false)
                ->has('account.unmet', 4),
            );
    });

    it('closes the review screen entirely on the approver’s own account', function () {
        /*
         * A reviewer who also owns a business must not decide on it. This used
         * to be enforced by rendering the page with the decision controls
         * withheld — but the page lists the reviewer `internal_note` beside each
         * status change, so it also handed them the private notes written about
         * their own application. §7.2 puts that beyond the applicant, whoever
         * else they happen to be, so membership now refuses the screen itself.
         */
        $own = testBusinessAccount(AccountStatus::ApprovalPending);
        $own->memberships()->create([
            'user_id' => $this->approver->id,
            'role' => AccountRole::Owner->value,
        ]);

        $this->actingAs($this->approver)
            ->get(route('admin.activations.show', $own))
            ->assertForbidden();
    });
});

describe('approving', function () {
    it('activates the account and returns to the queue', function () {
        $account = testAccountReadyForActivation();

        $this->actingAs($this->approver)
            ->post(route('admin.activations.approve', $account))
            ->assertRedirect(route('admin.activations.index'));

        expect($account->fresh()->status)->toBe(AccountStatus::Active);
    });

    it('accepts an account whose payment is paid but whose status still says payment pending', function () {
        // How an applicant looked after paying, before the status followed the
        // payment: every requirement met, the label stale, nothing stamped.
        $account = testAccountReadyForActivation();
        $account->forceFill([
            'status' => AccountStatus::PaymentPending,
            'approval_pending_at' => null,
        ])->save();

        $this->actingAs($this->approver)
            ->get(route('admin.activations.show', $account))
            ->assertInertia(fn (Assert $page) => $page
                ->where('account.is_ready', true)
                ->where('account.can_approve', true));

        $this->actingAs($this->approver)
            ->post(route('admin.activations.approve', $account))
            ->assertRedirect(route('admin.activations.index'))
            ->assertSessionHasNoErrors();

        expect($account->fresh()->status)->toBe(AccountStatus::Active)
            ->and($account->fresh()->activated_at)->not->toBeNull();
    });

    it('reports the blocking conditions rather than failing opaquely', function () {
        // A condition can come undone between the page rendering and the submit.
        $account = testAccountReadyForActivation();
        Payment::where('business_account_id', $account->id)
            ->update(['status' => PaymentStatus::Pending]);

        $this->actingAs($this->approver)
            ->post(route('admin.activations.approve', $account))
            ->assertSessionHasErrors('activation');

        expect($account->fresh()->status)->toBe(AccountStatus::ApprovalPending);
    });

    it('refuses an approver acting on their own account', function () {
        $own = testBusinessAccount(AccountStatus::ApprovalPending);
        $own->memberships()->create([
            'user_id' => $this->approver->id,
            'role' => AccountRole::Owner->value,
        ]);

        $this->actingAs($this->approver)
            ->post(route('admin.activations.approve', $own))
            ->assertForbidden();
    });

    it('refuses someone who may view but not approve', function () {
        // A KYC Manager holds account.view for context, not account.approve.
        $account = testAccountReadyForActivation();

        $viewer = testPlatformStaff(PlatformRole::KycManager);

        $this->actingAs($viewer)
            ->post(route('admin.activations.approve', $account))
            ->assertForbidden();

        expect($account->fresh()->status)->toBe(AccountStatus::ApprovalPending);
    });
});

describe('requesting corrections', function () {
    it('sends exactly the fields that are wrong back to the partner, each with its note (D117)', function () {
        $account = testAccountReadyForActivation();

        $this->actingAs($this->approver)
            ->post(route('admin.activations.send-back', $account), [
                'fields' => ['business_name' => 'Use the name on your trade licence', 'business_email' => null],
                'reason' => 'Name does not match the licence.',
                'feedback' => 'Two details need fixing.',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.activations.show', $account));

        $account->refresh();

        expect($account->status)->toBe(AccountStatus::KycApproved)
            ->and($account->approval_pending_at)->toBeNull()
            ->and($account->hasSubmittedApplication())->toBeFalse()
            ->and($account->correction_sections)->toBe(['business'])
            // Stored as JSON, whose keys come back in its own order.
            ->and($account->correction_fields)->toEqual(['business_name' => 'Use the name on your trade licence', 'business_email' => null])
            ->and($account->business_setup_completed_at)->toBeNull()
            ->and($account->personal_details_completed_at)->not->toBeNull();

        Notification::assertSentTo(
            $account->owner,
            ApplicationCorrectionRequested::class,
            fn (ApplicationCorrectionRequested $notification) => $notification->feedback === 'Two details need fixing.'
                && $notification->fields === ['business_name' => 'Use the name on your trade licence', 'business_email' => null],
        );
        expect(AuditLog::where('action', 'account.application_correction_requested')->count())->toBe(1);
    });

    it('tells the partner a default message when nothing was written', function () {
        $account = testAccountReadyForActivation();

        $this->actingAs($this->approver)
            ->post(route('admin.activations.send-back', $account), ['fields' => ['business_name' => null]])
            ->assertSessionHasNoErrors();

        Notification::assertSentTo(
            $account->owner,
            ApplicationCorrectionRequested::class,
            fn (ApplicationCorrectionRequested $notification) => $notification->feedback === __('reasons.sent_back.application'),
        );
    });

    it('refuses a send-back that names nothing, or a field that does not exist', function () {
        $account = testAccountReadyForActivation();

        $this->actingAs($this->approver)
            ->post(route('admin.activations.send-back', $account), ['fields' => [], 'reason' => 'x'])
            ->assertSessionHasErrors('send_back');
        $this->actingAs($this->approver)
            ->post(route('admin.activations.send-back', $account), ['fields' => ['password' => 'x'], 'reason' => 'x'])
            ->assertSessionHasErrors('send_back');

        expect($account->fresh()->status)->toBe(AccountStatus::ApprovalPending);
    });

    it('cannot send back documents that were never approved by sections, and says so', function () {
        // A round from before sections (no batch version) cannot be reopened one part at a time.
        $account = testAccountReadyForActivation();

        $this->actingAs($this->approver)
            ->post(route('admin.activations.send-back', $account), ['kyc_documents' => ['trade_licence' => 'x'], 'reason' => 'x'])
            ->assertSessionHasErrors(['send_back' => __('activation.send_back.errors.kyc_not_approved')]);

        expect($account->fresh()->status)->toBe(AccountStatus::ApprovalPending);
    });

    it('keeps an account whose documents were sent back out of the queue, and will not approve it', function () {
        // Stranded by the old "Send back for corrections" (D117): approved KYC,
        // submitted application, status waiting on documents.
        $account = testAccountReadyForActivation();
        $account->forceFill(['status' => AccountStatus::KycResubmissionRequired, 'approval_pending_at' => null])->save();

        $this->actingAs($this->approver)
            ->get(route('admin.activations.index'))
            ->assertInertia(fn (Assert $page) => $page->has('accounts.data', 0));

        $this->actingAs($this->approver)
            ->get(route('admin.activations.show', $account))
            ->assertInertia(fn (Assert $page) => $page
                ->where('account.is_ready', false)
                ->where('account.unmet', ['The identity documents were sent back for correction.'])
                ->where('conditions.1.met', false)
                ->where('conditions.1.state', 'sent_back'));

        $this->actingAs($this->approver)
            ->post(route('admin.activations.approve', $account))
            ->assertSessionHasErrors('activation');

        expect($account->fresh()->status)->toBe(AccountStatus::KycResubmissionRequired);
    });
});

describe('suspending', function () {
    it('is a separate permission from approving', function () {
        // §5.3, D18. Suspension removes the ability to trade and must not be
        // reachable by everyone who happens to work the approval queue.
        $account = testAccountReadyForActivation();

        $approveOnly = User::factory()->staff()->create();
        $approveOnly->givePermissionTo('account.view', 'account.approve');

        $this->actingAs($approveOnly)
            ->post(route('admin.activations.suspend', $account), [
                'reason' => 'Identity documents belong to a different person.',
            ])
            ->assertForbidden();

        // The same role can still send it back for correction.
        $this->actingAs($approveOnly)
            ->post(route('admin.activations.send-back', $account), [
                'fields' => ['business_name' => 'Use the name on the trade licence'],
                'reason' => 'Name unclear.',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();
    });

    it('requires a recorded reason', function () {
        $account = testAccountReadyForActivation();

        $this->actingAs($this->approver)
            ->post(route('admin.activations.suspend', $account), [])
            ->assertSessionHasErrors('reason');

        expect($account->fresh()->status)->toBe(AccountStatus::ApprovalPending);
    });

    it('suspends an application that should not proceed', function () {
        $account = testAccountReadyForActivation();

        $this->actingAs($this->approver)
            ->post(route('admin.activations.suspend', $account), [
                'reason' => 'Identity documents belong to a different person.',
                'internal_note' => 'Escalated to compliance.',
            ])
            ->assertRedirect(route('admin.activations.index'));

        expect($account->fresh()->status)->toBe(AccountStatus::Suspended)
            ->and($account->fresh()->approval_pending_at)->toBeNull();
    });

    it('keeps the internal note off the account holder’s record', function () {
        // §7.3 keeps private review notes private.
        $account = testAccountReadyForActivation();

        $this->actingAs($this->approver)
            ->post(route('admin.activations.suspend', $account), [
                'reason' => 'Identity documents belong to a different person.',
                'internal_note' => 'Escalated to compliance.',
            ]);

        $change = $account->statusHistory()->first();

        expect($change->internal_note)->toBe('Escalated to compliance.')
            ->and($change->user_visible_note)->toBeNull();

        Notification::assertSentTo(
            $account->owner,
            AccountSuspended::class,
            fn (AccountSuspended $notification) => $notification->note === null,
        );
    });

    it('records a sensitive audit entry', function () {
        $account = testAccountReadyForActivation();

        $this->actingAs($this->approver)
            ->post(route('admin.activations.suspend', $account), [
                'reason' => 'Identity documents belong to a different person.',
            ]);

        $entry = AuditLog::where('action', 'account.suspended')->first();

        expect($entry)->not->toBeNull()
            ->and($entry->is_sensitive)->toBeTrue()
            ->and($entry->actor_id)->toBe($this->approver->id);
    });

    it('is not a permanent denial', function () {
        // Closure is terminal and belongs to the closure workflow (D18).
        // Suspension must stay reversible or it becomes closure by the back door.
        $account = testAccountReadyForActivation();

        $this->actingAs($this->approver)
            ->post(route('admin.activations.suspend', $account), [
                'reason' => 'Identity documents belong to a different person.',
            ]);

        expect($account->fresh()->status->transitionsTo())->not->toBe([]);
    });
});

describe('what was given for verification, on the review', function () {
    /**
     * A ready account whose approved round was asked with this address section.
     *
     * @param  array<int, array<string, mixed>>  $address  the section's items
     */
    function reviewKycAccount(array $address, string $section = 'Address Verification'): BusinessAccount
    {
        Storage::fake('kyc');
        $by = testPlatformStaff(PlatformRole::SuperAdmin);
        $batch = KycBatch::create([
            'key' => 'review_details', 'name' => 'Review details', 'audience' => KycAudience::Account,
            'is_active' => true, 'is_default' => true, 'selfie_mode' => 'disabled',
        ]);
        app(SaveKycBatchStructure::class)->handle($batch, [
            ['name' => 'Identity Verification', 'rule' => 'any', 'required' => true, 'requirements' => IdentityDocuments::options()],
            ['name' => $section, 'rule' => 'all', 'required' => false, 'requirements' => $address],
        ], $by);
        app(PublishKycBatchVersion::class)->handle($batch->refresh(), $by);

        $account = testAccountReadyForActivation();
        $account->kycSubmissions()->sole()->forceFill(['kyc_batch_version_id' => $batch->refresh()->latestVersion()->id])->save();

        return $account;
    }

    function reviewKycRound(BusinessAccount $account): PartnerKycRound
    {
        return new PartnerKycRound($account->kycSubmissions()->sole(), app(KycDocumentStore::class));
    }

    /** @return array{0: string, 1: string} */
    function reviewKycKeys(BusinessAccount $account, string $item, string $label): array
    {
        foreach (reviewKycRound($account)->definition()->groups() as $group) {
            foreach ($group['requirements'] as $requirement) {
                foreach ($requirement['slots'] as $slot) {
                    if ($requirement['name'] === $item && $slot['label'] === $label) {
                        return [$requirement['key'], $slot['key']];
                    }
                }
            }
        }

        throw new RuntimeException("No {$item} › {$label}");
    }

    /** @return array<string, mixed> */
    function reviewKycTyped(string $label, bool $sensitive = false): array
    {
        return ['label' => $label, 'evidence' => 'value', 'required' => true, 'value_label' => $label, 'format' => 'text', 'sensitive' => $sensitive];
    }

    it('shows the date of birth, the masked ID number and the address as typed, in Bangla too', function () {
        $account = reviewKycAccount([['name' => 'Personal Address', 'required' => true, 'slots' => [reviewKycTyped('Full address')]]]);
        $round = reviewKycRound($account);
        $round->saveValue(...[...reviewKycKeys($account, 'National ID', 'National ID number'), '1990123456789']);
        $round->saveValue(...[...reviewKycKeys($account, 'National ID', 'Date of birth'), '1990-03-25']);
        $round->saveValue(...[...reviewKycKeys($account, 'Personal Address', 'Full address'), 'বাড়ি ১২, রোড ৫, ঢাকা']);

        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin), 'web')
            ->get(route('admin.activations.show', $account))
            ->assertOk()
            ->assertDontSee('1990123456789')
            ->assertInertia(fn (Assert $page) => $page
                ->where('kyc.facts.date_of_birth', '25 Mar 1990')
                ->where('kyc.facts.id_document', 'National ID')
                ->where('kyc.facts.id_number.preview', '•••••••••6789')
                ->where('kyc.address.text', 'বাড়ি ১২, রোড ৫, ঢাকা')
                ->where('kyc.can_reveal', true));
    });

    it('keeps the address masked where it is marked sensitive', function () {
        $account = reviewKycAccount([['name' => 'Personal Address', 'required' => true, 'slots' => [reviewKycTyped('Full address', sensitive: true)]]]);
        reviewKycRound($account)->saveValue(...[...reviewKycKeys($account, 'Personal Address', 'Full address'), 'House 12, Road 5, Dhaka']);

        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin), 'web')
            ->get(route('admin.activations.show', $account))
            ->assertDontSee('House 12')
            ->assertInertia(fn (Assert $page) => $page
                ->where('kyc.address.text', null)
                ->where('kyc.address.hidden.label', 'Full address'));
    });

    it('masks the address and offers no document to staff who may not open what was sent', function () {
        $account = reviewKycAccount([['name' => 'Personal Address', 'required' => true, 'slots' => [reviewKycTyped('Full address')]]]);
        reviewKycRound($account)->saveValue(...[...reviewKycKeys($account, 'Personal Address', 'Full address'), 'House 12, Road 5, Dhaka']);
        $staff = testPlatformStaff(PlatformRole::SuperAdmin);
        $staff->syncRoles([]);
        $staff->givePermissionTo('account.view');

        $this->actingAs($staff->refresh(), 'web')
            ->get(route('admin.activations.show', $account))
            ->assertOk()
            ->assertDontSee('House 12')
            ->assertInertia(fn (Assert $page) => $page
                ->where('kyc.address.text', null)
                ->where('kyc.address.can_open', false)
                ->where('kyc.can_reveal', false));
    });

    it('offers the document sent as proof of a home address, never the business one', function () {
        $file = ['label' => 'Copy', 'evidence' => 'file', 'required' => true, 'mimes' => ['image/jpeg', 'image/png', 'application/pdf'], 'max_kb' => 5120];
        $account = reviewKycAccount([
            ['name' => 'Business Address', 'required' => true, 'slots' => [$file]],
            ['name' => 'Personal Address', 'required' => true, 'slots' => [$file]],
        ], 'Business Verification');
        $round = reviewKycRound($account);
        $round->attachFile(...[...reviewKycKeys($account, 'Business Address', 'Copy'), UploadedFile::fake()->image('shop.jpg')]);
        $round->attachFile(...[...reviewKycKeys($account, 'Personal Address', 'Copy'), UploadedFile::fake()->image('home.jpg')]);

        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin), 'web')
            ->get(route('admin.activations.show', $account))
            ->assertInertia(fn (Assert $page) => $page
                ->where('kyc.address.text', null)
                ->has('kyc.address.documents', 1)
                ->where('kyc.address.documents.0.label', 'Personal Address')
                ->where('kyc.address.documents.0.original_name', 'home.jpg')
                ->where('kyc.address.can_open', true));
    });

    it('shows nothing given for an account whose round holds nothing', function () {
        $this->actingAs($this->approver, 'web')
            ->get(route('admin.activations.show', testAccountReadyForActivation()))
            ->assertInertia(fn (Assert $page) => $page
                ->where('kyc.round', null)
                ->where('kyc.facts.id_number', null)
                ->where('kyc.address', null));
    });
});
