<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Account\Actions\ChangeSuspensionEnd;
use App\Domain\Account\Actions\CloseAccount;
use App\Domain\Account\Actions\CompleteAccountManually;
use App\Domain\Account\Actions\ReactivateAccount;
use App\Domain\Account\Actions\ReopenAccount;
use App\Domain\Account\Actions\SuspendAccount;
use App\Domain\Account\ActivationRequirements;
use App\Domain\Account\ContactVerification\ContactVerificationLog;
use App\Domain\Account\ContactVerification\ContactVerifications;
use App\Domain\Account\ContactVerification\ManualCheckMethod;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Enums\AccountType;
use App\Domain\Account\Enums\Gender;
use App\Domain\Account\Exceptions\ActivationBlocked;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\OnboardingApplication;
use App\Domain\Account\OnboardingProgress;
use App\Domain\Account\Queries\AccountDirectory;
use App\Domain\Account\Queries\AccountDossier;
use App\Domain\Account\Queries\ContactVerificationState;
use App\Domain\Account\Queries\PartnerSearch;
use App\Domain\Account\Queries\PartnerSettlement;
use App\Domain\Kyc\Actions\CaptureRoundRequirements;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Kyc\Queries\KycStanding;
use App\Domain\Kyc\Queries\KycUpdateRequestOptions;
use App\Domain\Kyc\Queries\SubmittedKyc;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\Package;
use App\Domain\Package\Models\UserPackage;
use App\Domain\Restriction\Queries\RestrictionPanel;
use App\Domain\Website\Models\Website;
use App\Http\Controllers\Admin\Concerns\ReadsSuspensionPeriod;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Localization\Countries;
use App\Support\Localization\InternationalMobile;
use App\Support\StateMachine\Exceptions\IllegalStateTransition;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * One trading business, in full (P1-79).
 *
 * Distinct from the activation queue, which is scoped to accounts *awaiting*
 * activation — a trading account never appears there, so this is the only place
 * the §7.2 "request a KYC update" action can live (FD-1).
 *
 * Read-only wherever another task owns the action. The screen exists to answer
 * questions about an account; the one thing it does is ask for fresh KYC.
 */
class AccountController extends Controller
{
    use ReadsSuspensionPeriod;

    /** Columns the directory may sort by. A whitelist, not the parameter. */
    protected const SORTABLE = ['name', 'created_at', 'activated_at', 'status'];

    public function __construct(
        protected AccountDossier $dossier,
        protected CaptureRoundRequirements $requirements,
        protected AccountDirectory $directory,
    ) {}

    /**
     * Every Client/Partner business, as an operations list.
     *
     * The activation queue answers "who is waiting on us"; this answers "who
     * are our accounts", which is the question nobody could ask before —
     * a trading business was reachable only by knowing its URL.
     *
     * **A directory, not a dossier.** No KYC document, payout detail, secret
     * or wallet figure is selected here; those live behind their own abilities
     * on the detail screen.
     */
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', BusinessAccount::class);

        $sort = $request->string('sort')->toString();
        $direction = $request->string('direction')->toString() === 'asc' ? 'asc' : 'desc';

        $accounts = $this->directory
            ->builder($request->only([
                'search', 'state', 'status', 'kyc_status', 'kyc_reverification',
                'package', 'package_status', 'facility', 'wallet_restriction',
                'registered_from', 'registered_to', 'activated_from', 'activated_to',
            ]))
            ->reorder()
            // Searching, the partner it plainly is comes first, unless a column was chosen to sort by.
            ->when(! in_array($sort, self::SORTABLE, true), fn ($query) => app(PartnerSearch::class)->rank($query, $request->string('search')->toString()))
            ->orderBy(in_array($sort, self::SORTABLE, true) ? $sort : 'created_at', $direction)
            // How many features staff have restricted, for the pill beside the status (D137).
            ->withCount(['featureRestrictions as restrictions_in_force' => fn ($query) => $query->inForce()])
            ->paginate(25)
            ->withQueryString()
            ->through(fn (BusinessAccount $account) => [
                'id' => $account->public_id,
                'partner_number' => $account->partner_number,
                'name' => $account->name,
                'owner' => $account->owner?->name,
                'email' => $account->owner?->email,
                'mobile' => $account->owner?->mobile,
                'email_verified' => $account->owner?->email_verified_at !== null,
                'mobile_verified' => $account->owner?->mobile_verified_at !== null,
                'status_label' => $account->status->label(),
                'status_tone' => $account->status->tone(),
                'restrictions_in_force' => (int) ($account->restrictions_in_force ?? 0),
                'package' => $account->currentPackage?->package?->name,
                'package_status' => $account->currentPackage?->status->label(),
                'registered_at' => $account->created_at?->toIso8601String(),
                'activated_at' => $account->activated_at?->toIso8601String(),
            ]);

        return Inertia::render('admin/accounts/index', [
            'accounts' => $accounts,
            'summary' => $this->directory->summary(),
            'packages' => Package::query()
                ->orderBy('name')
                ->get(['public_id', 'name'])
                ->map(fn (Package $package) => [
                    'id' => $package->public_id,
                    'name' => $package->name,
                ]),
            'filters' => $request->only([
                'search', 'state', 'status', 'kyc_status', 'kyc_reverification',
                'package', 'package_status', 'facility', 'wallet_restriction',
                'registered_from', 'registered_to', 'activated_from', 'activated_to',
                'sort', 'direction',
            ]),
        ]);
    }

    public function show(Request $request, BusinessAccount $account): Response
    {
        // `viewDossier`, not `view`: this screen carries internal reasons and
        // reviewer notes, and `view` admits the account's own members (§7.2).
        Gate::authorize('viewDossier', $account);

        $subscription = $this->dossier->subscription($account);
        $blockers = $this->blockers($account);
        /** @var User $viewer */
        $viewer = $request->user();
        $requestOptions = app(KycUpdateRequestOptions::class)->forAccount($account, $viewer);

        /** @var User $viewer */
        $viewer = $request->user();

        return Inertia::render('admin/accounts/show', [
            /*
             * A signed, expiring link made for this administrator (see
             * DashboardAccessController), or null when they may not use one.
             */
            'dashboard_url' => Gate::allows('openDashboard', $account) && $account->owner !== null
                ? DashboardAccessController::partnerLink($account, $viewer)
                : null,

            /*
             * `business`, not `account`. `HandleInertiaRequests` shares an
             * `account` prop describing the *viewer's* own account, and a page
             * prop of the same name overwrites it — which left the sidebar badge
             * naming the business being looked at and the "My business" group
             * appearing for platform staff who have no account at all.
             */
            'business' => $this->dossier->identity($account),
            'account_type_options' => AccountType::options(),
            'status_history' => $this->dossier->statusHistory($account),
            'kyc_rounds' => $this->dossier->kycRounds($account),
            // Where the KYC stands now, shown the same way as a vendor's.
            'kyc' => app(KycStanding::class)->forPartner($account, $viewer),
            // Everything the partner sent, read-only, beside it (D130).
            'kyc_submitted' => $submitted = app(SubmittedKyc::class)->forPartner($account, $viewer),
            // What the cards show: the KYC's own facts, then numbers staff typed in (D134).
            'kyc_facts' => app(SubmittedKyc::class)->cardFacts($account, $submitted['facts'] ?? null),
            'can_reveal_kyc' => $viewer->can('viewSensitive', KycBatch::class),
            // Single features stopped without suspending, and their history (D137).
            'restrictions' => app(RestrictionPanel::class)->for($account),
            /*
             * The partner's websites once set up, by the address each is
             * reached at, each opening its page here (D130). A website with no
             * domain yet has no address to show.
             */
            'websites' => Website::query()->forAccount($account)->whereNotNull('domain')->orderBy('id')->get()
                ->map(fn (Website $website) => [
                    'address' => (string) $website->host(),
                    'url' => Gate::allows('view', $website) ? route('admin.websites.show', $website->public_id) : null,
                ])->values()->all(),
            'subscription' => $subscription['current'],
            'subscription_history' => $subscription['history'],
            'payments' => $this->dossier->payments($account),
            'staff' => $this->dossier->staff($account),

            /*
             * Who can sign in, and whether they still can (§6, P1-17). A
             * different question from `staff`, which is about what somebody may
             * do inside the business — a locked person keeps their role and
             * loses the platform.
             */
            'people' => $this->dossier->people($account),

            /*
             * The plans an administrator could grant this account (§8.3, P1-40).
             * Only what is on sale — assigning an archived plan would hand out
             * terms nobody can renew onto.
             */
            'assignable_packages' => Package::query()
                ->available()
                ->orderBy('fee')
                ->get()
                // Asked of each package, because the policy refuses an archived
                // one on its own terms — a single class-level answer would
                // offer plans the action then declines.
                ->filter(fn (Package $package) => Gate::allows('assign', $package))
                ->map(fn (Package $package) => [
                    'slug' => $package->slug,
                    'name' => $package->name,
                ])
                ->values()
                ->all(),

            /*
             * What a verification update may ask for (§7.2): the batches it may
             * be made on, each with the verifications it can ask for again —
             * identity as one, each business document on its own — and what it
             * may cost the business while open (§7.4). Shared with Manage KYC.
             */
            'kyc_consequences' => $requestOptions['consequences'],
            'kyc_batches' => $requestOptions['batches'],
            'can_choose_kyc_batch' => $requestOptions['can_choose_batch'],

            // Until when it is suspended, and the lengths to choose from (D149).
            'suspension' => $this->suspensionProps($account),

            // What has to be settled before it may be closed (D148); empty when nothing has.
            'unsettled' => ! $account->isClosed() && Gate::allows('close', $account)
                ? app(PartnerSettlement::class)->forStaff($account, $viewer)
                : [],

            'can' => [
                /*
                 * Permission **and** the invariant together. Super Admin passes
                 * every policy through `Gate::before`, so a permission check
                 * alone would offer the button on an account the action will
                 * refuse — the round already in progress is the same guard the
                 * action applies, surfaced before the click rather than after.
                 */
                'request_kyc_update' => $blockers === []
                    && Gate::allows('requestUpdate', [KycSubmission::class, $account]),

                /*
                 * Withdrawing a round (§7.2). The permission only — *which*
                 * round may be withdrawn rides on each row's
                 * `is_withdrawable`, because that is a fact about the round
                 * rather than about the person looking at it.
                 */
                'withdraw_kyc_request' => Gate::allows('requestUpdate', [KycSubmission::class, $account]),

                /*
                 * Suspension was previously reachable only from the activation
                 * queue, which holds no trading account — so a business that
                 * had already activated could not be suspended from anywhere.
                 * The invariant rides with the permission here too: the two
                 * are mutually exclusive by status, and offering both would
                 * be offering one that will certainly be refused.
                 */
                'suspend' => ! $account->isActivated()
                    ? false
                    : Gate::allows('suspendTrading', $account),
                'reactivate' => $account->status === AccountStatus::Suspended
                    && Gate::allows('reactivate', $account),
                // Another end for the suspension it is under (D149).
                'change_suspension' => $account->isSuspended()
                    && Gate::allows('suspendTrading', $account),
                // Closing it, or opening a closed one again (D148).
                'close' => ! $account->isClosed() && Gate::allows('close', $account),
                'reopen' => $account->isClosed() && Gate::allows('reopen', $account),
                // Stopping single features, changing or ending that (D137).
                'restrict' => Gate::allows('restrictFeatures', $account),

                // Confirming a contact by hand and managing the owner's
                // password-setup link: each its own permission.
                /*
                 * Finishing onboarding by hand. Only while the account is still
                 * on the funnel: an active, suspended or closed one has its own
                 * actions, and offering this there would offer a refusal.
                 */
                'upload_kyc_document' => Gate::allows('uploadKycDocument', $account),
                'verify_kyc_on_the_spot' => Gate::allows('verifyKycOnTheSpot', $account),
                'complete_manually' => $this->isOnOnboardingFunnel($account)
                    && Gate::allows('completeManually', $account),
                'verify_contact' => Gate::allows('verifyContact', $account),
                'verify_email' => Gate::allows('verifyContactChannel', [$account, 'email']),
                'verify_mobile' => Gate::allows('verifyContactChannel', [$account, 'mobile']),
                'send_verification_code' => Gate::allows('sendVerificationCode', $account),
                'manage_identity' => Gate::allows('manageIdentity', $account),
                // Assigning a package with its payment waived (D109).
                'waive_activation_payment' => $account->status->isOnboarding()
                    && Gate::allows('waiveActivationPayment', $account),
                // Taking away the package of a partner still being set up
                // (D109), so another can be assigned. Never once it is paid.
                'remove_package' => $this->canRemovePackage($account),
            ],

            /*
             * The current values behind the "Edit details" dialog, and the
             * closed sets it picks from. Sent only to someone who may edit.
             */
            'editable_details' => $account->owner === null || ! Gate::allows('manageIdentity', $account) ? null : [
                'business_name' => $account->name,
                'name' => $account->owner->name,
                'email' => $account->owner->email,
                'mobile' => $account->owner->mobile,
                'dialling_codes' => app(InternationalMobile::class)->options(),
                // The stored date as the date input wants it (YYYY-MM-DD).
                'date_of_birth' => $account->owner->getRawOriginal('date_of_birth'),
                'gender' => $account->owner->gender,
                'country' => $account->owner->country,
                'nationality' => $account->owner->nationality,
                'countries' => app(Countries::class)->options(),
                'genders' => Gender::options(),
            ],

            /*
             * The one "Edit details" pop-up (D128): what each of its fields
             * starts from and picks from. Sent only to someone who may edit.
             */
            'profile_edit' => $account->owner === null || ! Gate::allows('manageIdentity', $account) ? null : $this->profileEdit($account),

            // Email/mobile standing, including what staff confirmed by hand
            // and why (staff-only).
            'contact' => $account->owner === null ? null : app(ContactVerificationState::class)->for($account->owner),
            'verification_history' => $account->owner === null ? [] : app(ContactVerificationLog::class)->history($account->owner),
            'verification_links' => $account->owner === null || ! Gate::allows('sendVerificationCode', $account) ? null : [
                'email' => $account->owner->email_verified_at === null ? app(ContactVerifications::class)->link($account->owner, 'email') : null,
                'mobile' => $account->owner->mobile_verified_at === null && filled($account->owner->mobile) ? app(ContactVerifications::class)->link($account->owner, 'mobile') : null,
            ],
            'check_methods' => ManualCheckMethod::options(),

            'blockers' => $blockers,

            /*
             * Where the partner is in setting up, read from the same records as
             * their own stepper (D109), so both panels say the same thing.
             * Null once the account is no longer being set up.
             */
            'onboarding' => $account->status->isOnboarding() ? app(OnboardingProgress::class)->for($account) : null,

            /*
             * Everything the partner gave (D117), read from the same records as
             * the activation review and their own forms: nothing is copied.
             * Banij may correct it while the account is being set up.
             */
            'application' => app(OnboardingApplication::class)->summary($account),
            'application_edit' => $account->status->isOnboarding() && $viewer->can('manageIdentity', $account)
                ? app(OnboardingApplication::class)->staffForm($account)
                : null,
            'activation_payment' => $account->isActivated() ? null : app(ActivationRequirements::class)->activationPaymentEvidence($account),
            'activation_review_url' => $account->status->isOnboarding() && $viewer->can('viewDossier', $account)
                ? route('admin.activations.show', $account)
                : null,
        ]);
    }

    /**
     * The edit pop-up's starting values and choices (D128), from the same
     * records as the application edit, so both open on the same facts.
     *
     * @return array<string, mixed>
     */
    protected function profileEdit(BusinessAccount $account): array
    {
        /** @var User $owner */
        $owner = $account->owner;
        $form = app(OnboardingApplication::class)->staffForm($account);
        $onboarding = $account->status->isOnboarding();

        return [
            'onboarding' => $onboarding,
            'values' => [
                'legal_name' => $form['personal']['legal_name'],
                'country' => $form['personal']['country'],
                'date_of_birth' => $owner->getRawOriginal('date_of_birth'),
                'gender' => $owner->gender,
                'email' => $form['personal']['email'],
                'mobile' => $form['personal']['mobile'],
                'issuing_country' => $form['personal']['issuing_country'],
                'business_name' => $form['business']['name'],
                'business_mobile' => $form['business']['mobile'],
                'business_email' => $form['business']['email'],
                'business_address' => $form['business']['address'],
                'domain_name' => $form['domain']['name'],
                'domain_extension' => $form['domain']['extension'],
            ],
            // The owner's home in the Banij format, filled in from the card (D133).
            'home_address' => ($home = app(OnboardingApplication::class)->residentialAddress($account)) === null
                ? null
                : app(OnboardingApplication::class)->addressForm($home),
            // Which KYC numbers the pop-up may fill in, and whether the round is open (D133).
            'kyc' => (fn (array $round) => [
                'open' => $round['open'],
                'fields' => array_keys($round['targets']),
                'documents' => array_map(fn (array $each) => ['key' => $each['key'], 'name' => $each['name'], 'number_label' => $each['number_label']], $round['documents']),
                'document' => $round['document'],
                // Per field: into the KYC, kept as typed in by staff, or held by the KYC (D134).
                'modes' => $round['modes'],
            ])(
                app(SubmittedKyc::class)->targetsForPartner($account),
            ),
            'email_verified' => $form['personal']['email_verified'],
            'mobile_verified' => $form['personal']['mobile_verified'],
            // Vouching by hand is offered while the account is set up (D120).
            'can_verify_email' => $onboarding && $form['personal']['can_verify_email'],
            'can_verify_mobile' => $onboarding && $form['personal']['can_verify_mobile'],
            'countries' => $form['countries'],
            'issuing_countries' => $form['nationalities'],
            'genders' => Gender::options(),
            'dialling_codes' => $form['dialling_codes'],
            'extensions' => $form['extensions'],
        ];
    }

    /**
     * Complete a business's onboarding by hand and activate it.
     *
     * Verifies the owner's contacts, approves KYC, waives the activation
     * payment and activates, each as a recorded decision (see
     * {@see CompleteAccountManually}). A reason is required.
     */
    public function completeManually(Request $request, BusinessAccount $account, CompleteAccountManually $action): RedirectResponse
    {
        Gate::authorize('completeManually', $account);

        /** @var User $staff */
        $staff = $request->user();

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        try {
            $action->handle($account, $staff, $validated['reason']);
        } catch (ActivationBlocked $blocked) {
            throw ValidationException::withMessages([
                'reason' => $blocked->reasons ?: [$blocked->getMessage()],
            ]);
        } catch (InvalidArgumentException|IllegalStateTransition $refused) {
            throw ValidationException::withMessages(['reason' => $refused->getMessage()]);
        }

        return back()->with('success', __('account.complete_manually.done'));
    }

    /**
     * Whether the package of a partner still being set up may be taken away
     * (D109): they have one, no money was received for it, and the viewer may
     * hand out packages.
     */
    protected function canRemovePackage(BusinessAccount $account): bool
    {
        if (! $account->status->isOnboarding()) {
            return false;
        }

        $package = UserPackage::query()
            ->where('business_account_id', $account->id)
            ->whereIn('status', [UserPackageStatus::PendingPayment, ...UserPackageStatus::entitling()])
            ->with('package')
            ->latest('id')
            ->first()?->package;

        return $package !== null
            && ! app(ActivationRequirements::class)->activationPaymentSettled($account)
            && Gate::allows('assign', $package);
    }

    protected function isOnOnboardingFunnel(BusinessAccount $account): bool
    {
        return ! $account->isActivated()
            && ! in_array($account->status, [
                AccountStatus::Suspended,
                AccountStatus::Closed,
                AccountStatus::TemporarilyRestricted,
                AccountStatus::TemporarilyDisabled,
            ], true);
    }

    /**
     * Stop a trading business (§5.3).
     *
     * Its own endpoint on this screen rather than a reuse of the activation
     * queue's: that one is scoped to accounts awaiting activation, and a
     * trading account never appears in it.
     */
    public function suspend(Request $request, BusinessAccount $account, SuspendAccount $action): RedirectResponse
    {
        // `suspendTrading`, not `suspend`: the latter is the activation
        // queue's decision about an applicant and rides on `account.reject`.
        // Stopping a live business is `account.suspend`.
        Gate::authorize('suspendTrading', $account);

        /** @var User $staff */
        $staff = $request->user();

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'feedback' => ['nullable', 'string', 'max:1000'],
            'internal_note' => ['nullable', 'string', 'max:2000'],
            ...$this->suspensionPeriodRules(),
        ]);

        try {
            $action->handle(
                account: $account,
                decidedBy: $staff->id,
                reason: $validated['reason'],
                userVisibleNote: $validated['feedback'] ?? null,
                internalNote: $validated['internal_note'] ?? null,
                until: $this->suspensionEnd($validated),
            );
        } catch (InvalidArgumentException|IllegalStateTransition $refused) {
            throw ValidationException::withMessages(['reason' => $refused->getMessage()]);
        }

        return back()->with('success', __('Account suspended.'));
    }

    /**
     * Give a suspension in force another end (D149): later, sooner, or none.
     */
    public function changeSuspension(Request $request, BusinessAccount $account, ChangeSuspensionEnd $action): RedirectResponse
    {
        Gate::authorize('suspendTrading', $account);

        /** @var User $staff */
        $staff = $request->user();

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'feedback' => ['nullable', 'string', 'max:1000'],
            ...$this->suspensionPeriodRules(),
        ]);

        try {
            $action->handle($account, $staff->id, $this->suspensionEnd($validated), $validated['reason'], $validated['feedback'] ?? null);
        } catch (InvalidArgumentException $refused) {
            throw ValidationException::withMessages(['reason' => $refused->getMessage()]);
        }

        return back()->with('success', __('account.suspension.changed'));
    }

    /**
     * Lift a suspension (§5.3).
     *
     * The same authority as imposing one — a reversible decision nobody can
     * reverse is closure under a kinder name.
     */
    public function reactivate(Request $request, BusinessAccount $account, ReactivateAccount $action): RedirectResponse
    {
        Gate::authorize('reactivate', $account);

        /** @var User $staff */
        $staff = $request->user();

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'feedback' => ['nullable', 'string', 'max:1000'],
            'internal_note' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $action->handle(
                account: $account,
                decidedBy: $staff->id,
                reason: $validated['reason'],
                userVisibleNote: $validated['feedback'] ?? null,
                internalNote: $validated['internal_note'] ?? null,
            );
        } catch (InvalidArgumentException|IllegalStateTransition $refused) {
            throw ValidationException::withMessages(['reason' => $refused->getMessage()]);
        }

        return back()->with('success', __('Account reactivated.'));
    }

    /**
     * Close a partner's account (D148): everything in it stops, nothing is deleted.
     */
    public function close(Request $request, BusinessAccount $account, CloseAccount $action): RedirectResponse
    {
        Gate::authorize('close', $account);

        /** @var User $staff */
        $staff = $request->user();
        $validated = $this->validateClosure($request);

        try {
            $action->handle($account, $staff->id, $validated['reason'], $validated['feedback'] ?? null);
        } catch (InvalidArgumentException|IllegalStateTransition $refused) {
            throw ValidationException::withMessages(['reason' => $refused->getMessage()]);
        }

        return back()->with('success', __('account.closure.closed'));
    }

    /**
     * Open a closed account again (D148), at the status it was closed from.
     */
    public function reopen(Request $request, BusinessAccount $account, ReopenAccount $action): RedirectResponse
    {
        Gate::authorize('reopen', $account);

        /** @var User $staff */
        $staff = $request->user();
        $validated = $this->validateClosure($request);

        try {
            $change = $action->handle($account, $staff->id, $validated['reason'], $validated['feedback'] ?? null);
        } catch (InvalidArgumentException|IllegalStateTransition $refused) {
            throw ValidationException::withMessages(['reason' => $refused->getMessage()]);
        }

        return back()->with('success', __('account.closure.reopened', ['status' => $change->to_status->label()]));
    }

    /**
     * @return array{reason: string, feedback?: string|null}
     */
    protected function validateClosure(Request $request): array
    {
        return $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'feedback' => ['nullable', 'string', 'max:1000'],
        ]);
    }

    /**
     * Why the request action is unavailable, in the reader's own words.
     *
     * Named rather than implied: a disabled button that will not say why sends
     * an administrator to support to find out.
     *
     * @return array<int, string>
     */
    protected function blockers(BusinessAccount $account): array
    {
        $latest = KycSubmission::query()
            ->where('business_account_id', $account->id)
            ->orderByDesc('round')
            ->first();

        if ($latest === null) {
            return [__('kyc.request.never_submitted')];
        }

        if ($latest->status->isEditable() || $latest->status->awaitsReview()) {
            return [__('kyc.request.already_in_progress')];
        }

        return [];
    }
}
