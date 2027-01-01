<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Account\Actions\ActivateAccount;
use App\Domain\Account\Actions\HoldAccountActivation;
use App\Domain\Account\Actions\RecordPreferredDomainCheck;
use App\Domain\Account\Actions\SendApplicationBack;
use App\Domain\Account\Actions\SuspendAccount;
use App\Domain\Account\ActivationRequirements;
use App\Domain\Account\ApplicationFields;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Exceptions\ActivationBlocked;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\OnboardingApplication;
use App\Domain\Account\Queries\PartnerSearch;
use App\Domain\Account\Queries\PendingActivationQuery;
use App\Domain\Billing\Models\Payment;
use App\Domain\Kyc\Actions\SendBackApprovedKycSections;
use App\Domain\Kyc\Batch\KycReviewRefused;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Kyc\Queries\SubmittedKyc;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\StateMachine\Exceptions\IllegalStateTransition;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * The activation approval queue (§5.1, §44).
 *
 * The last gate before someone can trade. Everything upstream — verification,
 * KYC, payment — is a precondition this screen displays but does not re-decide;
 * what it decides is whether a human is willing to let this account onto the
 * platform.
 */
class ActivationReviewController extends Controller
{
    /** Columns the table may sort by. A whitelist, not the parameter itself. */
    protected const SORTABLE = ['approval_pending_at', 'created_at', 'name'];

    public function __construct(
        protected ActivationRequirements $requirements,
        protected OnboardingApplication $application,
    ) {}

    public function index(Request $request, PendingActivationQuery $pending): Response
    {
        Gate::authorize('viewAny', BusinessAccount::class);

        $accounts = $pending->builder()
            // The owner comes along for the row: the queue shows a business, but
            // a reviewer identifies it by the person behind it.
            ->with('owner:id,name,email,mobile,country')
            ->when($request->string('search')->toString(), fn ($query, string $search) => app(PartnerSearch::class)->narrow($query, $search, 'business_accounts.id'))
            ->when(
                in_array($request->string('sort')->toString(), self::SORTABLE, true),
                fn ($query) => $query->reorder(
                    $request->string('sort')->toString(),
                    $request->string('direction')->toString() === 'desc' ? 'desc' : 'asc',
                ),
            )
            ->paginate(25)
            ->withQueryString()
            ->through(fn (BusinessAccount $account) => [
                'id' => $account->public_id,
                'name' => $account->name,
                'owner' => $account->owner?->name,
                'email' => $account->owner?->email,
                'mobile' => $account->owner?->mobile,
                'country' => $account->owner?->country,
                'status_label' => $account->status->label(),
                'status_tone' => $account->status->tone(),
                'ready_since' => $account->approval_pending_at?->toIso8601String(),
                'waiting_days' => $this->waitingDays($account),
            ]);

        return Inertia::render('admin/activations/index', [
            'accounts' => $accounts,
        ]);
    }

    public function show(Request $request, BusinessAccount $account, SendBackApprovedKycSections $kycSections, SubmittedKyc $submittedKyc): Response
    {
        /*
         * `viewDossier`, not `view`. This page lists the status history
         * including its `internal_note`, and `view` admits the account's own
         * members — so an owner could read the reviewer's private notes about
         * their own application through this URL (§7.2).
         */
        Gate::authorize('viewDossier', $account);

        /** @var User $reviewer */
        $reviewer = $request->user();

        $unmet = $this->requirements->unmet($account);
        $submitted = $submittedKyc->forPartner($account, $reviewer);

        return Inertia::render('admin/activations/show', [
            'account' => [
                'id' => $account->public_id,
                'name' => $account->name,
                'owner' => $account->owner?->name,
                'email' => $account->owner?->email,
                'mobile' => $account->owner?->mobile,
                'country' => $account->owner?->country,
                'registered_at' => $account->created_at?->toIso8601String(),
                'status' => $account->status->value,
                'status_label' => $account->status->label(),
                'status_tone' => $account->status->tone(),
                // The queue is a view; this is the decision. Both ask the same
                // requirements object, and the action asks it a third time.
                'is_ready' => $unmet === [],
                'unmet' => $unmet,

                // Three separate abilities, not one. Suspension is a different
                // permission from approval (§5.3, D18), and the interface has to
                // show that rather than offering all three to whoever holds one.
                'can_approve' => $reviewer->can('approveActivation', $account),
                'can_request_resubmission' => $reviewer->can('requestKycResubmission', $account),
                'can_suspend' => $reviewer->can('suspend', $account),

                /*
                 * Whether the platform would have activated this account on
                 * its own (D27). A reviewer looking at a ready account needs to
                 * know why it is still here: because it is held, or because
                 * this request arrived in the moment before the automatic path
                 * ran. Holding is the same authority as approving, so it rides
                 * on the same ability.
                 */
                'is_held' => $account->activationIsHeld(),
                'hold_reason' => $account->activation_hold_reason,
                'held_at' => $account->activation_held_at?->toIso8601String(),
                'held_by' => $account->activationHeldBy?->name,
                'can_hold' => $reviewer->can('approveActivation', $account),
            ],

            // The three §5.1 conditions, each with the evidence behind it. A
            // reviewer approving an account should see what they are relying on,
            // not a green tick they have to take on trust.
            'conditions' => $this->conditions($account),

            // Everything the partner submitted (D39): personal details, business,
            // the preferred domain to check and buy by hand, and any correction
            // already asked for.
            'application' => $this->application->summary($account),

            // What they gave with their documents, on the same cards and by the
            // same rules as the account page (D130): numbers stay masked until
            // revealed, and each reveal is recorded.
            'kyc' => [
                'round' => $submitted['round'] ?? null,
                'facts' => $submittedKyc->cardFacts($account, $submitted['facts'] ?? null),
                'address' => $submitted['address'] ?? null,
                'can_reveal' => $reviewer->can('viewSensitive', KycBatch::class),
            ],

            // What can be sent back, one by one (D117): every field of the
            // application and every document the approved verification
            // requires (D120), each with its ready-made reasons.
            'send_back' => [
                'allowed' => $account->status->isOnboarding() && $reviewer->can('requestKycResubmission', $account),
                'fields' => ApplicationFields::options(),
                'kyc_sections' => $kycSections->available($account),
            ],

            // Banij correcting the application for the partner (D117).
            'edit' => $account->status->isOnboarding() && $reviewer->can('manageIdentity', $account)
                ? $this->application->staffForm($account)
                : null,

            'history' => $account->statusHistory()->with('changedBy:id,name')->get()
                ->map(fn ($change) => [
                    'to_status' => $change->to_status->label(),
                    'changed_by' => $change->changedBy?->name,
                    'reason' => $change->reason,
                    'internal_note' => $change->internal_note,
                    'user_visible_note' => $change->user_visible_note,
                    'created_at' => $change->created_at->toIso8601String(),
                ])->all(),
        ]);
    }

    public function approve(
        Request $request,
        BusinessAccount $account,
        ActivateAccount $activate,
    ): RedirectResponse {
        Gate::authorize('approveActivation', $account);

        /** @var User $reviewer */
        $reviewer = $request->user();

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $activate->handle($account, $reviewer->id, $validated['note'] ?? null);
        } catch (ActivationBlocked $blocked) {
            // Between the queue rendering and this request, a condition can have
            // come undone — a refunded payment, a withdrawn KYC approval. The
            // reviewer gets the reasons rather than a generic failure.
            throw ValidationException::withMessages([
                'activation' => $blocked->reasons ?: [$blocked->getMessage()],
            ]);
        }

        return to_route('admin.activations.index')->with('success', 'Account activated.');
    }

    /**
     * Send the application back for correction (D117): exactly what is wrong,
     * field by field and verification section by section, each with an
     * optional note, as one decision. It replaces the two sends this page had,
     * one of which only moved the account's status and left the partner with
     * nothing to fix.
     */
    public function sendBack(Request $request, BusinessAccount $account, SendApplicationBack $sendBack): RedirectResponse
    {
        Gate::authorize('requestKycResubmission', $account);

        /** @var User $reviewer */
        $reviewer = $request->user();

        $validated = $request->validate([
            'fields' => ['nullable', 'array'],
            'fields.*' => ['nullable', 'string', 'max:500'],
            // Single documents of the approved verification (D120).
            'kyc_documents' => ['nullable', 'array'],
            'kyc_documents.*' => ['nullable', 'string', 'max:500'],
            'reason' => ['required', 'string', 'max:1000'],
            // Left empty, the partner reads a default message (Project Owner, 2026-12-18).
            'feedback' => ['nullable', 'string', 'max:1000'],
            'internal_note' => ['nullable', 'string', 'max:2000'],
        ]);

        /** @var array<string, string|null> $fields */
        $fields = array_intersect_key($validated['fields'] ?? [], array_flip(ApplicationFields::askable()));
        /** @var array<string, string|null> $kycDocuments */
        $kycDocuments = $validated['kyc_documents'] ?? [];

        try {
            $sendBack->handle(
                account: $account,
                by: $reviewer,
                fields: $fields,
                kycDocuments: $kycDocuments,
                feedback: filled($validated['feedback'] ?? null) ? (string) $validated['feedback'] : __('reasons.sent_back.application'),
                reason: $validated['reason'],
                internalNote: $validated['internal_note'] ?? null,
            );
        } catch (InvalidArgumentException|KycReviewRefused|IllegalStateTransition $refused) {
            throw ValidationException::withMessages(['send_back' => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('activation.send_back.sent')]);

        return to_route('admin.activations.show', $account);
    }

    /**
     * Record what staff found when they checked the preferred domain by hand
     * (D39). The only source of "available" there is: Banij has no registrar
     * connection, and nothing is bought here.
     */
    public function domainCheck(Request $request, BusinessAccount $account, RecordPreferredDomainCheck $record): RedirectResponse
    {
        Gate::authorize('approveActivation', $account);

        /** @var User $reviewer */
        $reviewer = $request->user();

        $validated = $request->validate([
            'result' => ['required', Rule::in([RecordPreferredDomainCheck::AVAILABLE, RecordPreferredDomainCheck::UNAVAILABLE])],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $record->handle($account, $reviewer, $validated['result'], $validated['note'] ?? null);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['result' => $exception->getMessage()]);
        }

        return back();
    }

    public function suspend(
        Request $request,
        BusinessAccount $account,
        SuspendAccount $suspend,
    ): RedirectResponse {
        // A separate permission from approval (§5.3, D18). Suspension removes
        // the ability to trade and must not be reachable by everyone who can
        // approve.
        Gate::authorize('suspend', $account);

        /** @var User $reviewer */
        $reviewer = $request->user();

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'feedback' => ['nullable', 'string', 'max:1000'],
            'internal_note' => ['nullable', 'string', 'max:2000'],
        ]);

        $suspend->handle(
            account: $account,
            decidedBy: $reviewer->id,
            reason: $validated['reason'],
            userVisibleNote: $validated['feedback'] ?? null,
            internalNote: $validated['internal_note'] ?? null,
        );

        return to_route('admin.activations.index')
            ->with('success', 'Account suspended.');
    }

    /**
     * Take this account off the automatic activation path, or put it back on
     * (D27).
     *
     * Behind `approveActivation` rather than a permission of its own: holding
     * decides whether the platform may activate without a person, which is the
     * same authority as activating. Suspension stays separate — that one takes
     * the ability to trade away, and this one does not.
     *
     * A hold does not activate or refuse anything. It turns the automatic path
     * off so a reviewer decides instead, and the reviewer's own decision is
     * still `approve`, `requestResubmission` or `suspend`.
     */
    public function hold(
        Request $request,
        BusinessAccount $account,
        HoldAccountActivation $holds,
    ): RedirectResponse {
        Gate::authorize('approveActivation', $account);

        /** @var User $reviewer */
        $reviewer = $request->user();

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'release' => ['nullable', 'boolean'],
        ]);

        $isRelease = (bool) ($validated['release'] ?? false);

        try {
            $isRelease
                ? $holds->release($account, $reviewer, $validated['reason'])
                : $holds->hold($account, $reviewer, $validated['reason']);
        } catch (InvalidArgumentException $refused) {
            throw ValidationException::withMessages(['reason' => $refused->getMessage()]);
        }

        return back()->with(
            'success',
            $isRelease ? 'Hold released.' : 'Activation held for review.',
        );
    }

    /**
     * Whole days this account has been waiting on us, or null if it is not yet
     * waiting on anyone but itself.
     */
    protected function waitingDays(BusinessAccount $account): ?int
    {
        $readySince = $account->approval_pending_at;

        if ($readySince === null) {
            return null;
        }

        return (int) $readySince->startOfDay()->diffInDays(now()->startOfDay());
    }

    /**
     * @return array<int, array{key: string, label: string, met: bool, detail: string|null, state: string}>
     */
    protected function conditions(BusinessAccount $account): array
    {
        $kyc = KycSubmission::query()
            ->where('business_account_id', $account->id)
            ->where('status', KycStatus::Approved)
            ->latest('reviewed_at')
            ->first();

        // Documents sent back after an approval (D117): the approval no longer stands.
        $kycSentBack = in_array($account->status, [AccountStatus::KycResubmissionRequired, AccountStatus::KycRejected], true);

        return [
            [
                'key' => 'verified',
                'label' => 'Email and mobile verified',
                // Verification is a fact about the owner, not the business.
                'met' => $this->requirements->ownerVerified($account),
                'detail' => $this->requirements->ownerVerified($account)
                    ? null
                    : ($account->owner?->email_verified_at === null ? 'Email not verified' : 'Mobile not verified'),
                // The card says the answer in a word or two (D120).
                'state' => $this->requirements->ownerVerified($account)
                    ? 'verified'
                    : ($account->owner?->email_verified_at === null ? 'email_unverified' : 'mobile_unverified'),
            ],
            [
                'key' => 'kyc',
                'label' => 'KYC approved',
                'met' => $kyc !== null && ! $kycSentBack,
                'detail' => $kycSentBack ? 'Sent back for correction' : $kyc?->reviewed_at?->toIso8601String(),
                'state' => match (true) {
                    $kycSentBack => 'sent_back',
                    $kyc !== null => 'approved',
                    default => 'not_approved',
                },
            ],
            [
                'key' => 'payment',
                'label' => 'Activation payment verified',
                // The same rule approval uses: a settled payment, a payment
                // Banij recorded as paid outside the platform or waived, or a
                // package Banij gave for nothing (D109).
                'met' => $this->requirements->activationPaid($account),
                'detail' => $this->requirements->activationPaymentEvidence($account),
                'state' => $this->requirements->activationPaymentKind($account) ?? 'unpaid',
            ],
            [
                'key' => 'application',
                'label' => 'Application submitted',
                // The partner's own submission (D39); a correction takes it back.
                'met' => $account->hasSubmittedApplication(),
                'detail' => $account->application_submitted_at?->toIso8601String(),
                'state' => $account->hasSubmittedApplication() ? 'submitted' : 'not_submitted',
            ],
        ];
    }
}
