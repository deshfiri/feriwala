<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Account\Actions\ChangeSuspensionEnd;
use App\Domain\Account\ContactVerification\ContactVerificationLog;
use App\Domain\Account\ContactVerification\ContactVerifications;
use App\Domain\Account\ContactVerification\ManualCheckMethod;
use App\Domain\Account\Queries\ContactVerificationState;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Kyc\Actions\DecideKycSection;
use App\Domain\Kyc\Batch\KycApprovalReadiness;
use App\Domain\Kyc\Batch\KycReviewRefused;
use App\Domain\Kyc\Batch\KycRoundPresenter;
use App\Domain\Kyc\Batch\KycSectionRefused;
use App\Domain\Kyc\Batch\RecordKycVerdict;
use App\Domain\Kyc\Batch\SupplierKycRound;
use App\Domain\Kyc\Enums\KycRoundPurpose;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Queries\KycStanding;
use App\Domain\Kyc\Queries\SubmittedKyc;
use App\Domain\Restriction\Queries\RestrictionPanel;
use App\Domain\Sourcing\Queries\ProductSuppliersSection;
use App\Domain\Supplier\Actions\ApproveSupplierKyc;
use App\Domain\Supplier\Actions\CompleteSupplierManually;
use App\Domain\Supplier\Actions\MarkSupplierKycVerified;
use App\Domain\Supplier\Actions\ReactivateSupplier;
use App\Domain\Supplier\Actions\RejectSupplierKyc;
use App\Domain\Supplier\Actions\RequestSupplierKycCorrection;
use App\Domain\Supplier\Actions\SuspendSupplier;
use App\Domain\Supplier\Enums\SupplierBusinessType;
use App\Domain\Supplier\Enums\SupplierKycStatus;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierDraft;
use App\Domain\Supplier\Models\SupplierKycDocument;
use App\Domain\Supplier\Models\SupplierKycSubmission;
use App\Domain\Supplier\Models\SupplierNote;
use App\Domain\Supplier\Queries\SupplierDocumentStatuses;
use App\Domain\Supplier\Queries\VendorSettlement;
use App\Domain\Supplier\SupplierKycDocumentStore;
use App\Domain\Supplier\SupplierPlaces;
use App\Domain\Supplier\SupplierProfile;
use App\Http\Controllers\Admin\Concerns\ReadsSuspensionPeriod;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\Supplier\SupplierKycCorrectionRequested;
use App\Support\Localization\InternationalMobile;
use App\Support\Search\Search;
use Illuminate\Contracts\Database\Query\Builder as AnyBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Staff review of Supplier applications (D25, P13-1, P13-7).
 *
 * One queue rather than two: a KYC decision *is* the Supplier decision in
 * this beta (see {@see ApproveSupplierKyc}), so there is no separate "KYC
 * review" screen distinct from the Supplier's own dossier.
 */
class SupplierController extends Controller
{
    use ReadsSuspensionPeriod;

    protected const SORTABLE = ['submitted_at', 'created_at'];

    /** A status filter of its own: Under review and Awaiting approval together. */
    public const IN_REVIEW = 'in_review';

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Supplier::class);

        $status = $request->string('status')->toString();
        $kyc = $request->string('kyc')->toString();
        $latestKyc = '(select s.status from supplier_kyc_submissions s where s.supplier_id = suppliers.id order by s.round desc limit 1)';

        $suppliers = Supplier::query()
            ->when(
                SupplierStatus::tryFrom($status) !== null,
                fn ($query) => $query->where('status', $status),
            )
            // The "In review" card: under review or awaiting the final approval.
            ->when(
                $status === self::IN_REVIEW,
                fn ($query) => $query->where(fn ($inReview) => $inReview
                    ->whereIn('status', [SupplierStatus::UnderReview->value, SupplierStatus::AwaitingApproval->value])
                    // A section sent on its own waits for staff too (D110), and
                    // so does a verification an active Vendor sent again (D114).
                    ->orWhereIn('id', SupplierKycSubmission::query()->whereNotNull('section_waiting_at')->select('supplier_id'))
                    ->orWhereIn('id', SupplierKycSubmission::query()
                        ->where('purpose', KycRoundPurpose::Reverification->value)
                        ->where('status', SupplierKycStatus::UnderReview->value)
                        ->select('supplier_id'))),
            )
            // A vendor by their ID (or its last six digits, or an old one), names, emails or mobile in any form, or the id in their address.
            ->tap(fn (AnyBuilder $query) => Search::in($query, $request->string('search')->toString(), [
                Search::vendor('suppliers.id'),
                Search::custom(whole: fn (AnyBuilder $any, string $typed) => $any->orWhere('suppliers.public_id', $typed)),
            ]))
            ->when(in_array($request->string('mobile_verified')->toString(), ['yes', 'no'], true), fn ($query) => $request->string('mobile_verified')->toString() === 'yes'
                ? $query->whereNotNull('mobile_verified_at')
                : $query->whereNull('mobile_verified_at'))
            ->when(in_array($request->string('email_verified')->toString(), ['yes', 'no'], true), fn ($query) => $request->string('email_verified')->toString() === 'yes'
                ? $query->whereNotNull('email_verified_at')
                : $query->whereNull('email_verified_at'))
            ->when($kyc === 'none', fn ($query) => $query->whereRaw("{$latestKyc} is null"))
            ->when(SupplierKycStatus::tryFrom($kyc) !== null, fn ($query) => $query->whereRaw("{$latestKyc} = ?", [$kyc]))
            ->when(SupplierBusinessType::tryFrom($request->string('business_type')->toString()) !== null, fn ($query) => $query->where('business_type', $request->string('business_type')->toString()))
            ->when($request->boolean('expiring'), fn ($query) => $query->whereIn('id', $this->expiringDocuments()->select('k.supplier_id')))
            ->when($request->filled('created_from'), fn ($query) => $query->where('created_at', '>=', $request->date('created_from')?->startOfDay()))
            ->when($request->filled('created_to'), fn ($query) => $query->where('created_at', '<=', $request->date('created_to')?->endOfDay()))
            ->when($request->filled('submitted_from'), fn ($query) => $query->where('submitted_at', '>=', $request->date('submitted_from')))
            ->when($request->filled('submitted_to'), fn ($query) => $query->where('submitted_at', '<=', $request->date('submitted_to')))
            ->select('suppliers.*')
            ->selectRaw("{$latestKyc} as kyc_status")
            // How many features staff have restricted, for the pill beside the status (D137).
            ->withCount(['featureRestrictions as restrictions_in_force' => fn ($query) => $query->inForce()])
            ->when(
                in_array($request->string('sort')->toString(), self::SORTABLE, true),
                fn ($query) => $query->orderBy(
                    $request->string('sort')->toString(),
                    $request->string('direction')->toString() === 'desc' ? 'desc' : 'asc',
                ),
                fn ($query) => $query->orderByDesc('created_at')->orderByDesc('id'),
            )
            ->paginate(25)
            ->withQueryString()
            ->through(fn (Supplier $supplier) => [
                'id' => $supplier->public_id,
                'reference' => $supplier->reference,
                'business_name' => $supplier->business_name,
                'business_type' => $supplier->business_type === null ? null : SupplierBusinessType::tryFrom($supplier->business_type)?->label(),
                'contact_person_name' => $supplier->contact_person_name,
                'email' => $supplier->email,
                'mobile' => $supplier->mobile,
                'email_verified' => $supplier->email_verified_at !== null,
                'mobile_verified' => $supplier->mobile_verified_at !== null,
                'kyc_status' => $supplier->getAttribute('kyc_status'),
                'kyc_status_label' => ($kycStatus = SupplierKycStatus::tryFrom((string) $supplier->getAttribute('kyc_status'))) === null ? null : $kycStatus->label(),
                'status' => $supplier->status->value,
                'status_label' => $supplier->status->label(),
                'status_tone' => $supplier->status->tone(),
                'restrictions_in_force' => (int) ($supplier->restrictions_in_force ?? 0),
                'submitted_at' => $supplier->submitted_at?->toIso8601String(),
                'created_at' => $supplier->created_at?->toIso8601String(),
            ]);

        return Inertia::render('admin/suppliers/index', [
            'suppliers' => $suppliers,
            'stats' => $this->stats(),
            'drafts' => Gate::allows('create', Supplier::class)
                ? SupplierDraft::query()->with('updatedBy:id,name')->orderByDesc('updated_at')->limit(50)->get()
                    ->map(fn (SupplierDraft $draft) => [
                        'id' => $draft->public_id,
                        'business_name' => $draft->business_name,
                        'contact_person_name' => $draft->contact_person_name,
                        'updated_at' => $draft->updated_at->toIso8601String(),
                        'updated_by' => $draft->updatedBy?->name,
                    ])
                : [],
            'filters' => $request->only([
                'search', 'status', 'kyc', 'mobile_verified', 'email_verified', 'business_type',
                'created_from', 'created_to', 'expiring', 'view',
            ]),
            'statuses' => [
                ...array_map(
                    fn (SupplierStatus $case) => ['value' => $case->value, 'label' => $case->label()],
                    SupplierStatus::cases(),
                ),
                ['value' => self::IN_REVIEW, 'label' => __('supplier.dashboard_admin.stats.in_review')],
            ],
            'kyc_statuses' => array_map(
                fn (SupplierKycStatus $case) => ['value' => $case->value, 'label' => $case->label()],
                SupplierKycStatus::cases(),
            ),
            'business_types' => SupplierBusinessType::options(),
            'can_create' => Gate::allows('create', Supplier::class),
        ]);
    }

    /**
     * The counts across the top of the Supplier workspace.
     *
     * @return array<string, int>
     */
    protected function stats(): array
    {
        $byStatus = Supplier::query()->toBase()->select('status', DB::raw('count(*) as total'))->groupBy('status')->pluck('total', 'status');
        $count = fn (SupplierStatus ...$statuses) => (int) collect($statuses)->sum(fn (SupplierStatus $s) => (int) ($byStatus[$s->value] ?? 0));

        return [
            'total' => (int) $byStatus->sum(),
            'active' => $count(SupplierStatus::Approved),
            'pending_verification' => $count(SupplierStatus::VerificationPending),
            'pending_kyc' => $count(SupplierStatus::KycPending, SupplierStatus::CorrectionRequired),
            'under_review' => $count(SupplierStatus::UnderReview),
            'awaiting_approval' => $count(SupplierStatus::AwaitingApproval),
            // One card for both review stages.
            'in_review' => $count(SupplierStatus::UnderReview, SupplierStatus::AwaitingApproval),
            'suspended' => $count(SupplierStatus::Suspended),
            'rejected' => $count(SupplierStatus::Rejected),
            'expiring_documents' => (int) DB::query()->fromSub($this->expiringDocuments()->select('k.supplier_id')->distinct(), 'e')->count(),
        ];
    }

    /**
     * Verified documents on a Supplier's current round that expire within the
     * reminder window or already have, newest verdict per document only.
     */
    protected function expiringDocuments(): Builder
    {
        return DB::table('supplier_kyc_evidence_reviews as r')
            ->join('supplier_kyc_submissions as k', 'k.id', '=', 'r.supplier_kyc_submission_id')
            ->where('r.status', RecordKycVerdict::ACCEPTED)
            ->whereNotNull('r.expires_on')
            ->where('r.expires_on', '<=', now()->addDays(SupplierDocumentStatuses::EXPIRING_DAYS)->toDateString())
            ->whereRaw('k.round = (select max(k2.round) from supplier_kyc_submissions k2 where k2.supplier_id = k.supplier_id)')
            ->whereNotExists(fn ($q) => $q->from('supplier_kyc_evidence_reviews as newer')
                ->whereColumn('newer.supplier_kyc_submission_id', 'r.supplier_kyc_submission_id')
                ->whereColumn('newer.requirement_key', 'r.requirement_key')
                ->whereRaw('newer.slot_key is not distinct from r.slot_key')
                ->whereColumn('newer.id', '>', 'r.id'));
    }

    public function show(Request $request, Supplier $supplier): Response
    {
        Gate::authorize('view', $supplier);

        /** @var User $reviewer */
        $reviewer = $request->user();

        $round = $supplier->kycSubmissions()->first();
        $statusHistory = $supplier->statusHistory()->with('changedBy')->get();

        return Inertia::render('admin/suppliers/show', [
            // A signed, expiring link made for this administrator (see
            // DashboardAccessController), or null when they may not use one.
            'dashboard_url' => Gate::allows('openDashboard', $supplier)
                ? DashboardAccessController::supplierLink($supplier, $reviewer)
                : null,
            // Where the vendor's KYC stands, shown the same way as a partner's.
            'kyc' => app(KycStanding::class)->forSupplier($supplier, $reviewer),
            // Everything the vendor sent, read-only, beside it (D130).
            'kyc_submitted' => $submitted = app(SubmittedKyc::class)->forSupplier($supplier, $reviewer),
            // What the cards show: the KYC's own facts, then numbers staff typed in (D134).
            'kyc_facts' => app(SubmittedKyc::class)->cardFacts($supplier, $submitted['facts'] ?? null),
            'can_reveal_kyc' => $reviewer->can('viewSensitive', KycBatch::class),
            // Which KYC numbers the Edit pop-ups may fill in, and whether the round is open (D133).
            'kyc_fill' => (fn (array $round) => [
                'open' => $round['open'],
                'fields' => array_keys($round['targets']),
                'documents' => array_map(fn (array $each) => ['key' => $each['key'], 'name' => $each['name'], 'number_label' => $each['number_label']], $round['documents']),
                'document' => $round['document'],
                'modes' => $round['modes'],
            ])(app(SubmittedKyc::class)->targetsForSupplier($supplier)),
            'supplier' => [
                'id' => $supplier->public_id,
                'reference' => $supplier->reference,
                'business_name' => $supplier->business_name,
                'contact_person_name' => $supplier->contact_person_name,
                'business_address' => $supplier->business_address,
                'email' => $supplier->email,
                'mobile' => $supplier->mobile,
                'trade_licence_number' => $supplier->trade_licence_number,
                'tax_identification_number' => $supplier->tax_identification_number,
                'status' => $supplier->status->value,
                'status_label' => $supplier->status->label(),
                'status_tone' => $supplier->status->tone(),
                'submitted_at' => $supplier->submitted_at?->toIso8601String(),
                'created_at' => $supplier->created_at?->toIso8601String(),
                'created_by' => $supplier->createdBy?->name,
                'kyc_verified_at' => $supplier->kyc_verified_at?->toIso8601String(),
                'country' => $supplier->country_code,
                'business_type' => $supplier->business_type,
                'business_type_label' => $supplier->business_type === null ? null : SupplierBusinessType::tryFrom($supplier->business_type)?->label(),
                'business_registration_number' => $supplier->business_registration_number,
                'business_description' => $supplier->business_description,
                'business_phone' => $supplier->business_phone,
                'business_email' => $supplier->business_email,
                'website_url' => $supplier->website_url,
                'warehouse_address' => $supplier->warehouse_address,
                'alternative_mobile' => $supplier->alternative_mobile,
                'identity_document_type' => $supplier->identity_document_type,
                // Never the whole number on a page: the last four digits.
                'identity_document_hint' => $supplier->identity_document_number === null ? null : '•••• '.mb_substr($supplier->identity_document_number, -4),
                'personal_address' => $supplier->personal_address,
                'must_change_password' => $supplier->must_change_password,
                'password_changed_at' => $supplier->password_changed_at?->toIso8601String(),
                'can_edit' => Gate::allows('update', $supplier),
                'can_manage_credentials' => Gate::allows('manageCredentials', $supplier),
                'can_send_code' => Gate::allows('sendVerificationCode', $supplier),
                'can_verify_email' => Gate::allows('verifyChannel', [$supplier, 'email']),
                'can_verify_mobile' => Gate::allows('verifyChannel', [$supplier, 'mobile']),
                'can_deactivate' => $supplier->status !== SupplierStatus::Closed && Gate::allows('deactivate', $supplier),
                'can_reopen' => $supplier->status === SupplierStatus::Closed && Gate::allows('reopen', $supplier),
                'can_reject' => $round !== null && self::roundAwaitsDecision($supplier, $round) && Gate::allows('reject', Supplier::class),
                'can_upload_kyc_document' => Gate::allows('uploadKycDocument', $supplier),
                'can_verify_contact' => Gate::allows('verify', $supplier),
                'can_manage_setup' => Gate::allows('update', $supplier),
                'can_decide' => Gate::allows('decide', Supplier::class),
                // One-click "Complete & activate", like a Partner account's.
                'can_complete' => CompleteSupplierManually::eligible($supplier) && Gate::allows('decide', Supplier::class),
                'can_suspend' => $supplier->status === SupplierStatus::Approved && Gate::allows('suspend', $supplier),
                'can_reactivate' => $supplier->status === SupplierStatus::Suspended && Gate::allows('reactivate', $supplier),
                'can_change_suspension' => $supplier->isSuspended() && Gate::allows('suspend', $supplier),
                'can_restrict' => Gate::allows('restrictFeatures', $supplier),
            ],
            // Until when it is suspended, and the lengths to choose from (D149).
            'suspension' => $this->suspensionProps($supplier),
            // What has to be settled before it may be closed (D148); empty when nothing has.
            'unsettled' => $supplier->status !== SupplierStatus::Closed && Gate::allows('deactivate', $supplier)
                ? app(VendorSettlement::class)->forStaff($supplier, $reviewer)
                : [],
            // A round waiting for a decision, so the KYC tab can say so.
            'kyc_awaits_decision' => $round !== null && self::roundAwaitsDecision($supplier, $round) && Gate::allows('decide', Supplier::class),
            'contact' => app(ContactVerificationState::class)->for($supplier),
            // Single features stopped without suspending, and their history (D137).
            'restrictions' => app(RestrictionPanel::class)->for($supplier),
            'assigned_products' => app(ProductSuppliersSection::class)->forSupplier($supplier, $reviewer),
            'profile_form' => Gate::allows('update', $supplier) ? $this->profileForm($supplier) : null,
            // The Banij addresses behind the business and warehouse text (D128).
            'place_forms' => Gate::allows('update', $supplier) ? app(SupplierPlaces::class)->forms($supplier) : null,
            'form_options' => [
                ...ManagedSupplierController::formOptions(),
                'check_methods' => ManualCheckMethod::options(),
            ],
            'verification_links' => Gate::allows('sendVerificationCode', $supplier) ? [
                'email' => $supplier->email_verified_at === null ? app(ContactVerifications::class)->link($supplier, 'email') : null,
                'mobile' => $supplier->mobile_verified_at === null ? app(ContactVerifications::class)->link($supplier, 'mobile') : null,
            ] : null,
            'verification_history' => app(ContactVerificationLog::class)->history($supplier),
            'notes' => $supplier->notes()->with('author:id,name')->limit(100)->get()->map(fn (SupplierNote $note) => [
                'id' => $note->id,
                'body' => $note->body,
                'author' => $note->author?->name,
                'created_at' => $note->created_at->toIso8601String(),
            ])->all(),
            'audit' => AuditLog::query()
                ->with('actor:id,name')
                ->where('auditable_type', Supplier::class)
                ->where('auditable_id', $supplier->id)
                ->orderByDesc('id')
                ->limit(50)
                ->get()
                ->map(fn (AuditLog $entry) => [
                    'id' => $entry->public_id,
                    'action' => $entry->action,
                    'actor' => $entry->actor->name ?? $entry->actor_label ?? $entry->actor_type,
                    'reason' => $entry->reason,
                    'before' => $entry->before,
                    'after' => $entry->after,
                    'created_at' => $entry->created_at->toIso8601String(),
                ])->all(),
            'status_history' => $statusHistory->map(fn ($change) => [
                'previous_status' => $change->previous_status?->label(),
                'new_status' => $change->new_status->label(),
                'changed_by' => $change->changedBy?->name,
                'changed_at' => $change->changed_at->toIso8601String(),
                'reason' => $change->reason,
                'public_note' => $change->public_note,
                'source' => $change->source->value,
            ])->all(),
        ]);
    }

    /**
     * Open a Supplier KYC document (§7.5-equivalent). Recorded as an audit
     * entry rather than a dedicated access-log table — the beta's document
     * volume does not warrant a second table, and the audit trail already
     * carries actor, time, and document identity without ever writing the
     * storage path into it.
     */
    /**
     * The edit form's starting values: each phone split back into its country
     * and national number for the phone field. Never the ID number itself.
     *
     * @return array<string, mixed>
     */
    protected function profileForm(Supplier $supplier): array
    {
        $mobiles = app(InternationalMobile::class);
        $country = $supplier->country_code;
        $phones = [];

        foreach (SupplierProfile::PHONES as $field => $countryField) {
            $split = $mobiles->split($supplier->getAttribute($field), $country);
            $phones[$field] = $split['national'] ?? $supplier->getAttribute($field);
            $phones[$countryField] = $split['country'] ?? $country;
        }

        $values = [];

        foreach (SupplierProfile::FIELDS as $field) {
            $values[$field] = $field === 'identity_document_number' ? '' : $supplier->getAttribute($field);
        }

        return [...$values, ...$phones];
    }

    /**
     * The vendor's KYC review on a page of its own: the evidence, group by group
     * or as a list, each document's standing, and the decisions. Reached from the
     * vendor's KYC tab and from Manage KYC; uploading stays on Manage KYC.
     */
    public function kycReview(
        Request $request,
        Supplier $supplier,
        KycRoundPresenter $presenter,
        KycApprovalReadiness $readiness,
        SupplierKycDocumentStore $store,
    ): Response {
        Gate::authorize('view', $supplier);
        // The vendor's identity documents, as a partner's: KYC staff only.
        Gate::authorize('viewAny', SupplierKycSubmission::class);

        /** @var User $reviewer */
        $reviewer = $request->user();

        $round = $supplier->kycSubmissions()->with(['documents', 'requirements', 'fields'])->first();

        // A round on a batch version is reviewed group by group; null for one that
        // keeps the flat document list.
        $batchRound = $round === null ? null : new SupplierKycRound($round, $store);
        $grouped = $batchRound === null ? null : $presenter->present($batchRound);

        return Inertia::render('admin/suppliers/kyc-review', [
            'supplier' => [
                'id' => $supplier->public_id,
                'reference' => $supplier->reference,
                'business_name' => $supplier->business_name,
                'status' => $supplier->status->value,
                'status_label' => $supplier->status->label(),
                'status_tone' => $supplier->status->tone(),
                'can_decide' => Gate::allows('decide', Supplier::class),
                'can_upload_kyc_document' => Gate::allows('uploadKycDocument', $supplier),
            ],
            'kyc' => app(KycStanding::class)->forSupplier($supplier, $reviewer),
            'batch' => $grouped === null || $batchRound === null ? null : [
                ...$grouped,
                'review' => [
                    'problems' => $readiness->problems($batchRound),
                    'corrections' => $readiness->corrections($batchRound),
                    'awaits_review' => $batchRound->awaitsReview(),
                    // Whoever reached this page may open a document; the route
                    // authorises and records each opening.
                    'can_open_documents' => true,
                    'can_judge' => ($batchRound->awaitsReview() || $round->section_waiting_at !== null)
                        && Gate::allows('review', $round)
                        && Gate::allows('review', KycBatch::class),
                    'can_view_sensitive' => Gate::allows('viewSensitive', KycBatch::class),
                ],
            ],
            'round' => $round === null ? null : [
                'id' => $round->public_id,
                'status' => $round->status->value,
                'status_label' => $round->status->label(),
                'submitted_at' => $round->submitted_at?->toIso8601String(),
                'awaits_review' => self::roundAwaitsDecision($supplier, $round),
                'can_request_correction' => $round->status->value === 'under_review' && Gate::allows('review', $round),
                // Asked again while active (D114).
                'is_reverification' => $round->isReverification(),
                'can_reject' => true,
                'request_instructions' => $round->isReverification() ? $round->request_instructions : null,
                'documents' => $round->documents->map(fn (SupplierKycDocument $document) => [
                    'id' => $document->public_id,
                    'type' => $document->document_type,
                    'label' => $round->requirements->firstWhere('key', $document->document_type)->name
                        ?? $document->document_type,
                    'original_name' => $document->original_name,
                    'size_bytes' => $document->size_bytes,
                    'mime_type' => $document->mime_type,
                ])->all(),
                'fields' => $round->fields->map(fn ($field) => [
                    'label' => $round->requirements->firstWhere('key', $field->key)->name ?? $field->key,
                    'value' => $field->value,
                ])->all(),
                'missing_required' => $round->requirements
                    ->where('is_required', true)
                    ->filter(fn ($requirement) => ($requirement->requires_file && ! $round->documents->contains('document_type', $requirement->key))
                        || ($requirement->requires_value && ! $round->fields->contains('key', $requirement->key)))
                    ->pluck('name')
                    ->values()
                    ->all(),
            ],
            'documents' => $round === null ? [] : app(SupplierDocumentStatuses::class)->for($round),
        ]);
    }

    /**
     * Whether the Vendor's newest round waits for staff to decide it: a first
     * verification while the Vendor is under review, or one an active Vendor
     * was asked for again and has sent (D114).
     */
    public static function roundAwaitsDecision(Supplier $supplier, SupplierKycSubmission $round): bool
    {
        return $round->isReverification()
            ? $round->status === SupplierKycStatus::UnderReview
            : $supplier->status->awaitsDecision();
    }

    public function showDocument(Request $request, Supplier $supplier, SupplierKycDocument $document, SupplierKycDocumentStore $store, RecordAuditLog $audit): HttpResponse
    {
        Gate::authorize('view', $supplier);

        abort_unless($document->submission()->where('supplier_id', $supplier->id)->exists(), 404);

        // An identity document, as a partner's is: KYC staff only, not anyone
        // who may open the vendor.
        Gate::authorize('view', $document->submission);

        /** @var User $reviewer */
        $reviewer = $request->user();

        // Saved as a file rather than opened on the page (D130): recorded as such.
        $download = $request->boolean('download');

        $audit->handle((new AuditEntry(
            action: $download ? 'supplier_kyc.document_downloaded' : 'supplier_kyc.document_viewed',
            auditableType: SupplierKycDocument::class,
            auditableId: $document->id,
            after: ['document_type' => $document->document_type],
            module: PermissionModule::SupplierKyc->value,
        ))->withContext($request));

        $contents = $store->read($document);

        return response($contents, 200, [
            'Content-Type' => $document->mime_type,
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive, nosnippet',
            ...($download ? ['Content-Disposition' => sprintf(
                'attachment; filename="%s"',
                addslashes(basename($document->original_name)),
            )] : []),
        ]);
    }

    public function requestCorrection(Request $request, Supplier $supplier, RequestSupplierKycCorrection $action): RedirectResponse
    {
        $round = $supplier->kycSubmissions()->firstOrFail();

        Gate::authorize('review', $round);

        /** @var User $reviewer */
        $reviewer = $request->user();

        $validated = $request->validate([
            'feedback' => ['nullable', 'string', 'max:1000'],
            'internal_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        // On a round on a batch the rejected slots and the reviewer's notes on
        // them are the message. Otherwise, left empty, the Vendor reads a
        // default one (Project Owner, 2026-12-18).
        if ($round->kyc_batch_version_id === null && blank($validated['feedback'] ?? null)) {
            $validated['feedback'] = __('reasons.sent_back.kyc_resubmit');
        }

        try {
            $action->handle($round, $reviewer->id, $validated['feedback'] ?? '', $validated['internal_reason'] ?? null);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['feedback' => $e->getMessage()]);
        }

        return back()->with('success', 'Correction requested.');
    }

    /**
     * Approve one section of a Vendor's verification, or send it back, on its
     * own (D110). Approving changes nothing else: the Vendor is approved by
     * the Approve decision, as before. Sending a section back once everything
     * has been sent asks for the correction as before.
     */
    public function decideSection(
        Request $request,
        Supplier $supplier,
        DecideKycSection $decide,
        RequestSupplierKycCorrection $correction,
        SupplierKycDocumentStore $store,
        ApproveSupplierKyc $approve,
        MarkSupplierKycVerified $markVerified,
    ): RedirectResponse {
        $round = $supplier->kycSubmissions()->firstOrFail();

        Gate::authorize('review', $round);
        Gate::authorize('review', KycBatch::class);

        /** @var User $reviewer */
        $reviewer = $request->user();

        $validated = $request->validate([
            'section' => ['required', 'string', 'max:64'],
            'outcome' => ['required', Rule::in(['approve', 'send_back'])],
            'feedback' => ['nullable', 'string', 'max:1000'],
        ]);

        $batchRound = new SupplierKycRound($round, $store);

        try {
            if ($validated['outcome'] === 'approve') {
                // The last section approved approves the verification, as for a
                // Partner (D114): a Vendor's first is verified and waits to be
                // activated; one asked for again is approved, the Vendor active.
                if ($decide->approve($batchRound, $round, $validated['section'], $reviewer) && $batchRound->awaitsReview()) {
                    if ($round->isReverification()) {
                        $approve->handle($round->refresh(), $reviewer->id);
                    } else {
                        $markVerified->handle($supplier->refresh(), $reviewer->id);
                    }

                    return back()->with('success', __('kyc.section.round_approved'));
                }

                return back()->with('success', __('kyc.section.approved'));
            }

            $corrections = $decide->sendBack($batchRound, $round, $validated['section'], $reviewer, $validated['feedback'] ?? null);
            $feedback = trim(implode("\n", array_filter([trim((string) ($validated['feedback'] ?? '')), ...$corrections])));

            if ($batchRound->awaitsReview()) {
                $correction->handle($round, $reviewer->id, $feedback);
            } else {
                $supplier->notify((new SupplierKycCorrectionRequested($feedback))->locale($supplier->locale));
            }
        } catch (KycSectionRefused|KycReviewRefused|InvalidArgumentException $refused) {
            throw ValidationException::withMessages(['section' => $refused->getMessage()]);
        }

        return back()->with('success', __('kyc.section.sent_back'));
    }

    /**
     * Accept or reject evidence on a Supplier's round on a batch, slot by slot —
     * one or many verdicts in one post, landing whole or not at all.
     */
    public function reviewEvidence(
        Request $request,
        Supplier $supplier,
        RecordKycVerdict $record,
        SupplierKycDocumentStore $store,
        MarkSupplierKycVerified $markVerified,
    ): RedirectResponse {
        $round = $supplier->kycSubmissions()->firstOrFail();

        Gate::authorize('review', $round);
        Gate::authorize('review', KycBatch::class);

        /** @var User $reviewer */
        $reviewer = $request->user();

        $validated = $request->validate([
            'verdicts' => ['required', 'array', 'min:1', 'max:50'],
            'verdicts.*.requirement' => ['required', 'string', 'max:64'],
            'verdicts.*.slot' => ['required', 'string', 'max:48'],
            'verdicts.*.status' => ['required', Rule::in([RecordKycVerdict::ACCEPTED, RecordKycVerdict::REJECTED])],
            'verdicts.*.note' => ['nullable', 'string', 'max:500'],
            // When an accepted document stops being valid (a licence, a
            // passport), and a note only staff read.
            'verdicts.*.expires_on' => ['nullable', 'date', 'after:today'],
            'verdicts.*.internal_note' => ['nullable', 'string', 'max:1000'],
        ]);

        $details = [];

        foreach ($validated['verdicts'] as $verdict) {
            $details[$verdict['requirement'].'|'.$verdict['slot']] = [
                'expires_on' => $verdict['expires_on'] ?? null,
                'internal_note' => $verdict['internal_note'] ?? null,
            ];
        }

        $batchRound = (new SupplierKycRound($round, $store))->withVerdictDetails($details);

        try {
            DB::transaction(function () use ($validated, $record, $batchRound, $reviewer) {
                foreach ($validated['verdicts'] as $verdict) {
                    $record->handle($batchRound, $reviewer, $verdict['requirement'], $verdict['slot'], $verdict['status'], RecordKycVerdict::noteOrDefault($verdict['status'], $verdict['note'] ?? null));
                }
            });
        } catch (KycReviewRefused $refused) {
            throw ValidationException::withMessages(['verdicts' => $refused->getMessage()]);
        }

        // Every document verified: the account waits for activation.
        $markVerified->handle($supplier->refresh(), $reviewer->id);

        return back()->with('success', __('kyc.review.saved'));
    }

    /**
     * One typed value of a Supplier's round on a batch, in full. The page carries it
     * masked; this is the deliberate, recorded way to read it, behind its own
     * permission. The audit entry names the slot, never the value.
     */
    public function revealValue(
        Request $request,
        Supplier $supplier,
        SupplierKycDocumentStore $store,
        RecordAuditLog $audit,
    ): JsonResponse {
        Gate::authorize('view', $supplier);
        Gate::authorize('viewSensitive', KycBatch::class);

        $validated = $request->validate([
            'requirement' => ['required', 'string', 'max:64'],
            'slot' => ['required', 'string', 'max:48'],
        ]);

        $submission = $supplier->kycSubmissions()->firstOrFail();
        $round = new SupplierKycRound($submission, $store);
        $slot = $round->definition()?->slot($validated['requirement'], $validated['slot']);

        abort_unless($slot !== null && in_array($slot['evidence'], ['value', 'declaration'], true), 404);

        $value = $round->revealValue($validated['requirement'], $validated['slot']);

        abort_if($value === null, 404);

        $audit->handle((new AuditEntry(
            action: 'supplier_kyc.value_viewed',
            actorId: $request->user()?->id,
            auditableType: SupplierKycSubmission::class,
            auditableId: $submission->id,
            after: ['requirement' => $validated['requirement'], 'slot' => $validated['slot']],
            module: PermissionModule::SupplierKyc->value,
        ))->withContext($request));

        return response()->json(['value' => $value])->header('Cache-Control', 'no-store, private');
    }

    public function approve(Request $request, Supplier $supplier, ApproveSupplierKyc $action): RedirectResponse
    {
        Gate::authorize('decide', Supplier::class);

        $round = $supplier->kycSubmissions()->firstOrFail();

        /** @var User $reviewer */
        $reviewer = $request->user();

        $validated = $request->validate(['note' => ['nullable', 'string', 'max:1000']]);

        try {
            $action->handle($round, $reviewer->id, $validated['note'] ?? null);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['note' => $e->getMessage()]);
        }

        return to_route('admin.suppliers.index')->with('success', 'Vendor approved.');
    }

    public function reject(Request $request, Supplier $supplier, RejectSupplierKyc $action): RedirectResponse
    {
        Gate::authorize('reject', Supplier::class);

        $round = $supplier->kycSubmissions()->firstOrFail();

        /** @var User $reviewer */
        $reviewer = $request->user();

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $action->handle($round, $reviewer->id, $validated['reason'], $validated['note'] ?? null);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['reason' => $e->getMessage()]);
        }

        return to_route('admin.suppliers.index')->with('success', 'Vendor rejected.');
    }

    public function suspend(Request $request, Supplier $supplier, SuspendSupplier $action): RedirectResponse
    {
        Gate::authorize('suspend', $supplier);

        /** @var User $reviewer */
        $reviewer = $request->user();

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'note' => ['nullable', 'string', 'max:1000'],
            ...$this->suspensionPeriodRules(),
        ]);

        try {
            $action->handle($supplier, $reviewer->id, $validated['reason'], $validated['note'] ?? null, $this->suspensionEnd($validated));
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['reason' => $e->getMessage()]);
        }

        return back()->with('success', 'Vendor suspended.');
    }

    /** Give a suspension in force another end (D149), as for a partner. */
    public function changeSuspension(Request $request, Supplier $supplier, ChangeSuspensionEnd $action): RedirectResponse
    {
        Gate::authorize('suspend', $supplier);

        /** @var User $reviewer */
        $reviewer = $request->user();

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'note' => ['nullable', 'string', 'max:1000'],
            ...$this->suspensionPeriodRules(),
        ]);

        try {
            $action->handle($supplier, $reviewer->id, $this->suspensionEnd($validated), $validated['reason'], $validated['note'] ?? null);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['reason' => $e->getMessage()]);
        }

        return back()->with('success', __('account.suspension.changed'));
    }

    public function reactivate(Request $request, Supplier $supplier, ReactivateSupplier $action): RedirectResponse
    {
        Gate::authorize('reactivate', $supplier);

        /** @var User $reviewer */
        $reviewer = $request->user();

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $action->handle($supplier, $reviewer->id, $validated['reason'], $validated['note'] ?? null);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['reason' => $e->getMessage()]);
        }

        return back()->with('success', 'Vendor reactivated.');
    }
}
