<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Kyc\Actions\OpenKycDraft;
use App\Domain\Kyc\Actions\SubmitKyc;
use App\Domain\Kyc\Actions\UploadKycDocumentOnBehalf;
use App\Domain\Kyc\Batch\KycEvidenceRefused;
use App\Domain\Kyc\Batch\KycRound;
use App\Domain\Kyc\Batch\KycRoundPresenter;
use App\Domain\Kyc\Batch\PartnerKycRound;
use App\Domain\Kyc\Batch\RecordKycEvidence;
use App\Domain\Kyc\Batch\SupplierKycRound;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\Exceptions\KycIncomplete;
use App\Domain\Kyc\KycDocumentStore;
use App\Domain\Kyc\Models\KycDocument;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Kyc\Queries\ApplicableRequirements;
use App\Domain\Kyc\Queries\IssuingCountries;
use App\Domain\Kyc\Queries\KycUpdateRequestOptions;
use App\Domain\Supplier\Actions\OpenSupplierKycRound;
use App\Domain\Supplier\Actions\SubmitSupplierKyc;
use App\Domain\Supplier\Enums\SupplierKycStatus;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierKycRequirement;
use App\Domain\Supplier\Models\SupplierKycSubmission;
use App\Domain\Supplier\SupplierKycDocumentStore;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * A partner's or a vendor's KYC, managed from the admin panel on the same
 * screen they fill in themselves: every document as a card with its badges, a
 * file or a number for each, and "Send for review". The KYC team then approves
 * it from KYC Review as they would any other round.
 *
 * Everything goes on the round the applicant would be filling in, through the
 * same rules, via {@see UploadKycDocumentOnBehalf}: each file is marked as added
 * by staff and the audit log records who added what.
 */
class KycManageController extends Controller
{
    public function __construct(
        protected UploadKycDocumentOnBehalf $upload,
        protected OpenKycDraft $openPartnerRound,
        protected OpenSupplierKycRound $openSupplierRound,
        protected KycDocumentStore $partnerStore,
        protected SupplierKycDocumentStore $supplierStore,
        protected RecordKycEvidence $evidence,
        protected KycRoundPresenter $presenter,
        protected RecordAuditLog $audit,
    ) {}

    public function partner(Request $request, BusinessAccount $account, ApplicableRequirements $requirements): Response
    {
        Gate::authorize('uploadKycDocument', $account);

        $round = $this->openPartnerRound->handle($account);
        $viewer = $this->actor($request);

        // A correction: what the reviewer sent back, and why, is on the round before.
        $sentBack = $round->status->isEditable() ? $round->sentBackRound() : null;

        $staffUploaded = KycDocument::query()
            ->where('kyc_submission_id', $round->id)
            ->whereNotNull('uploaded_by_staff_id')
            ->with('documentType:id,key')
            ->get()
            ->map(fn (KycDocument $document) => $document->documentType?->key)
            ->filter()
            ->values()
            ->all();

        return Inertia::render('admin/kyc/manage', [
            'subject' => [
                'kind' => 'partner',
                'name' => $account->name,
                'number' => $account->partner_number,
                'status_label' => $account->status->label(),
                'status_tone' => $account->status->tone(),
                'back_url' => route('admin.accounts.show', $account->public_id),
            ],
            'submission' => [
                'status' => $round->status->value,
                'status_label' => $round->status->label(),
                'status_tone' => $round->status->tone(),
                'is_editable' => $round->status->isEditable(),
                'deadline_at' => $round->deadline_at?->toIso8601String(),
                'review_url' => ! $round->status->isEditable() && Gate::forUser($viewer)->allows('view', $round)
                    ? route('admin.kyc.show', $round->public_id)
                    : null,
                // The country that issued the document (D39), chosen here as on the partner's page.
                'issuing_country' => $round->issuing_country ?? $account->owner?->country,
            ],
            'issuing_countries' => app(IssuingCountries::class)->options(),
            // Approved, and allowed to: asking them to verify again (§7.2).
            'verify_again' => $round->status === KycStatus::Approved
                && Gate::forUser($viewer)->allows('requestUpdate', [KycSubmission::class, $account])
                ? [
                    'account_id' => $account->public_id,
                    ...$this->requestOptions($account, $viewer),
                ]
                : null,
            'feedback' => ($sentBack ?? $round)->reviews()->first()?->user_visible_feedback,
            'batch' => $this->presenter->present(
                new PartnerKycRound($round, $this->partnerStore),
                $sentBack === null ? null : new PartnerKycRound($sentBack, $this->partnerStore),
            ),
            'requirements' => array_map(
                fn (array $requirement) => [
                    ...$requirement,
                    'staff_uploaded' => in_array($requirement['key'], $staffUploaded, true),
                ],
                $requirements->forForm($account, $round),
            ),
            'endpoints' => [
                'document' => route('admin.accounts.kyc.documents.store', $account->public_id),
                'submit' => route('admin.accounts.kyc.submit', $account->public_id),
                'evidence' => route('admin.accounts.kyc.evidence', [$account->public_id, '__action__']),
                'issuing_country' => route('admin.accounts.kyc.issuing-country', $account->public_id),
                'preview' => route('kyc.documents.show', '__document__'),
            ],
        ]);
    }

    public function partnerDocument(Request $request, BusinessAccount $account): RedirectResponse
    {
        Gate::authorize('uploadKycDocument', $account);

        [$target, $file, $value] = $this->flatInput($request);

        $this->attempt(fn () => $this->upload->forPartnerMany(
            $account,
            $this->actor($request),
            $file === null ? [] : [$target => $file],
            $this->reason(),
            values: $value === null ? [] : [$target => $value],
        ));

        return back()->with('success', __('kyc.manage.saved'));
    }

    public function partnerEvidence(Request $request, BusinessAccount $account, string $action): RedirectResponse
    {
        Gate::authorize('uploadKycDocument', $account);

        return $this->recordEvidence(
            $request,
            $action,
            function () use ($account) {
                $submission = $this->editable($this->openPartnerRound->handle($account));

                return [new PartnerKycRound($submission, $this->partnerStore), $submission];
            },
            fn (array $files, array $values) => $this->upload->forPartnerMany($account, $this->actor($request), $files, $this->reason(), values: $values),
            'kyc',
            $account->id,
        );
    }

    /**
     * Which country issued the partner's document (D39), chosen by staff on
     * their behalf as the partner chooses it: saved on its own, recorded.
     */
    public function partnerIssuingCountry(Request $request, BusinessAccount $account, IssuingCountries $countries): RedirectResponse
    {
        Gate::authorize('uploadKycDocument', $account);

        // An ISO code is the same country whatever its case.
        $request->merge(['issuing_country' => strtoupper(trim((string) $request->input('issuing_country')))]);

        $validated = $request->validate([
            'issuing_country' => ['required', 'string', 'size:2', Rule::in($countries->codes())],
        ]);

        $round = $this->editable($this->openPartnerRound->handle($account));
        $round->forceFill(['issuing_country' => $validated['issuing_country']])->save();

        $this->record($request, 'kyc.issuing_country_on_behalf', $round, 'kyc', $account->id);

        return back();
    }

    public function partnerSubmit(Request $request, BusinessAccount $account, SubmitKyc $submit): RedirectResponse
    {
        Gate::authorize('uploadKycDocument', $account);

        $round = $this->editable($this->openPartnerRound->handle($account));

        if ($round->kyc_batch_version_id !== null) {
            $request->validate(['confirm' => ['accepted']]);
        }

        // The country that issued the document (D39): the partner's own, unless they chose one.
        if ($round->issuing_country === null && $account->owner?->country !== null) {
            $round->forceFill(['issuing_country' => strtoupper((string) $account->owner->country)])->save();
        }

        try {
            $submit->handle($round);
        } catch (KycIncomplete $incomplete) {
            throw ValidationException::withMessages(['submission' => $incomplete->getMessage()]);
        }

        $this->record($request, 'kyc.submitted_on_behalf', $round, 'kyc', $account->id);

        return back()->with('success', __('kyc.manage.sent'));
    }

    public function supplier(Request $request, Supplier $supplier): Response
    {
        Gate::authorize('uploadKycDocument', $supplier);

        $round = $this->openSupplierRound->handle($supplier);
        $round->load('documents');
        $documents = $round->documents->groupBy('document_type');
        $fields = $round->fields()->get()->keyBy('key');

        return Inertia::render('admin/kyc/manage', [
            'subject' => [
                'kind' => 'vendor',
                'name' => $supplier->business_name,
                'number' => $supplier->reference,
                'status_label' => $supplier->status->label(),
                'status_tone' => $supplier->status->tone(),
                'back_url' => route('admin.suppliers.show', $supplier->public_id),
            ],
            'submission' => [
                'status' => $round->status->value,
                'status_label' => $round->status->label(),
                'status_tone' => $this->supplierTone($round->status),
                'is_editable' => $round->status->isEditable(),
                'deadline_at' => $round->deadline_at?->toIso8601String(),
                // Once the vendor has sent anything, it is reviewed on its own page.
                'review_url' => $round->status === SupplierKycStatus::Draft || ! Gate::allows('view', $round) ? null : route('admin.suppliers.kyc.review', $supplier->public_id),
            ],
            'feedback' => $round->decision_note,
            // Approved and active, and allowed to: asking them to verify again,
            // as a Partner is asked (D114).
            'verify_again' => $round->status === SupplierKycStatus::Approved
                && $supplier->status === SupplierStatus::Approved
                && Gate::allows('requestUpdate', SupplierKycSubmission::class)
                ? [
                    'form_url' => route('admin.suppliers.kyc-update', $supplier->public_id),
                    ...app(KycUpdateRequestOptions::class)->forSupplier($supplier, $this->actor($request)),
                ]
                : null,
            'batch' => $this->presenter->present(new SupplierKycRound($round, $this->supplierStore)),
            'requirements' => $round->kyc_batch_version_id !== null ? [] : $round->requirements()->get()
                ->sortBy(fn (SupplierKycRequirement $requirement) => [$requirement->batch_sort_order, $requirement->sort_order, $requirement->id])
                ->values()
                ->map(function (SupplierKycRequirement $requirement) use ($documents, $fields) {
                    $document = $documents->get($requirement->key)?->last();

                    return [
                        'batch' => $requirement->batch_key === null ? null : [
                            'key' => $requirement->batch_key,
                            'name' => $requirement->batch_name,
                            'description' => $requirement->batch_description,
                        ],
                        'key' => $requirement->key,
                        'name' => $requirement->name,
                        'instructions' => $requirement->instructions,
                        'is_required' => $requirement->is_required,
                        'requires_file' => $requirement->requires_file,
                        'requires_value' => $requirement->requires_value,
                        'value_label' => $requirement->value_label,
                        'accepted_mime_types' => $requirement->accepted_mime_types,
                        'max_size_kb' => $requirement->max_size_kb,
                        'uploaded' => $document === null ? null : ['name' => $document->original_name, 'size_bytes' => $document->size_bytes],
                        'value_preview' => $fields->get($requirement->key)?->masked(),
                        'staff_uploaded' => $document?->getAttribute('uploaded_by_staff_id') !== null,
                    ];
                })->all(),
            'endpoints' => [
                'document' => route('admin.suppliers.kyc.manage.documents', $supplier->public_id),
                'submit' => route('admin.suppliers.kyc.manage.submit', $supplier->public_id),
                'evidence' => route('admin.suppliers.kyc.manage.evidence', [$supplier->public_id, '__action__']),
                'preview' => route('admin.suppliers.kyc.documents.show', [$supplier->public_id, '__document__']),
            ],
        ]);
    }

    public function supplierDocument(Request $request, Supplier $supplier): RedirectResponse
    {
        Gate::authorize('uploadKycDocument', $supplier);

        [$target, $file, $value] = $this->flatInput($request);

        $this->attempt(fn () => $this->upload->forSupplierMany(
            $supplier,
            $this->actor($request),
            $file === null ? [] : [$target => $file],
            $this->reason(),
            values: $value === null ? [] : [$target => $value],
        ));

        return back()->with('success', __('kyc.manage.saved'));
    }

    public function supplierEvidence(Request $request, Supplier $supplier, string $action): RedirectResponse
    {
        Gate::authorize('uploadKycDocument', $supplier);

        return $this->recordEvidence(
            $request,
            $action,
            function () use ($supplier) {
                $submission = $this->editable($this->openSupplierRound->handle($supplier));

                return [new SupplierKycRound($submission, $this->supplierStore), $submission];
            },
            fn (array $files, array $values) => $this->upload->forSupplierMany($supplier, $this->actor($request), $files, $this->reason(), values: $values),
            'supplier_kyc',
            null,
        );
    }

    public function supplierSubmit(Request $request, Supplier $supplier, SubmitSupplierKyc $submit): RedirectResponse
    {
        Gate::authorize('uploadKycDocument', $supplier);

        $round = $this->editable($this->openSupplierRound->handle($supplier));

        if ($round->kyc_batch_version_id !== null) {
            $request->validate(['confirm' => ['accepted']]);
        }

        try {
            $submit->handle($supplier);
        } catch (InvalidArgumentException $refused) {
            throw ValidationException::withMessages(['submission' => $refused->getMessage()]);
        }

        $this->record($request, 'supplier_kyc.submitted_on_behalf', $round, 'supplier_kyc', null);

        return back()->with('success', __('kyc.manage.sent'));
    }

    /**
     * One document or number of the flat list: `type:<key>` and its file or value.
     *
     * @return array{0: string, 1: UploadedFile|null, 2: string|null}
     */
    protected function flatInput(Request $request): array
    {
        $validated = $request->validate([
            'document_type' => ['required', 'string', 'max:64'],
            'file' => ['nullable', 'file', 'max:10240'],
            'value' => ['nullable', 'string', 'max:255'],
        ]);

        $file = $request->file('file');
        $value = filled($validated['value'] ?? null) ? trim((string) $validated['value']) : null;

        if (! $file instanceof UploadedFile && $value === null) {
            throw ValidationException::withMessages(['file' => __('kyc.upload_on_behalf.choose_a_file')]);
        }

        return ['type:'.$validated['document_type'], $file instanceof UploadedFile ? $file : null, $value];
    }

    /**
     * The checklist's own endpoints (D30), as the applicant's screen calls them:
     * a file or value goes through the on-behalf action, so it is marked as
     * added by staff; removing one and choosing between options are recorded
     * in the audit log.
     *
     * @param  callable(): array{0: KycRound, 1: KycSubmission|SupplierKycSubmission}  $round
     * @param  callable(array<string, UploadedFile>, array<string, string>): mixed  $store
     */
    protected function recordEvidence(Request $request, string $action, callable $round, callable $store, string $module, ?int $accountId): RedirectResponse
    {
        if (in_array($action, ['file', 'value'], true)) {
            $validated = $request->validate([
                'requirement' => ['required', 'string', 'max:64'],
                'slot' => ['required', 'string', 'max:48'],
                'file' => [$action === 'file' ? 'required' : 'nullable', 'file', 'max:10240'],
                'value' => [$action === 'value' ? 'required' : 'nullable', 'string', 'max:255'],
            ]);

            $target = 'slot:'.$validated['requirement'].':'.$validated['slot'];

            $this->attempt(fn () => $store(
                $action === 'file' ? [$target => $request->file('file')] : [],
                $action === 'value' ? [$target => (string) $validated['value']] : [],
            ), $action);

            return back();
        }

        $validated = $request->validate($action === 'remove'
            ? ['requirement' => ['required', 'string', 'max:64'], 'slot' => ['required', 'string', 'max:48']]
            : ['group' => ['required', 'string', 'max:48'], 'requirement' => ['required', 'string', 'max:64']]);

        [$kycRound, $submission] = $round();

        try {
            match ($action) {
                'remove' => $this->evidence->remove($kycRound, $validated['requirement'], $validated['slot']),
                'choose' => $this->evidence->choose($kycRound, $validated['group'], $validated['requirement']),
                default => $this->evidence->deselect($kycRound, $validated['group'], $validated['requirement']),
            };
        } catch (KycEvidenceRefused $refused) {
            throw ValidationException::withMessages([$action === 'remove' ? 'slot' : 'option' => $refused->getMessage()]);
        }

        $this->audit->handle(new AuditEntry(
            action: $module.'.evidence_'.$action.'_on_behalf',
            actorId: $this->actor($request)->id,
            auditableType: $submission::class,
            auditableId: $submission->getKey(),
            after: $validated,
            reason: $this->reason(),
            accountId: $accountId,
            module: $module,
        ));

        return back();
    }

    /**
     * @template T of KycSubmission|SupplierKycSubmission
     *
     * @param  T  $round
     * @return T
     */
    protected function editable(KycSubmission|SupplierKycSubmission $round): KycSubmission|SupplierKycSubmission
    {
        if (! $round->status->isEditable()) {
            throw ValidationException::withMessages(['submission' => __('kyc.manage.locked')]);
        }

        return $round;
    }

    /** A vendor round's status colour, matching the partner's. */
    protected function supplierTone(SupplierKycStatus $status): string
    {
        return match ($status) {
            SupplierKycStatus::Draft => 'neutral',
            SupplierKycStatus::Submitted, SupplierKycStatus::UnderReview => 'info',
            SupplierKycStatus::CorrectionRequired => 'warning',
            SupplierKycStatus::Approved => 'success',
            SupplierKycStatus::Rejected => 'danger',
        };
    }

    protected function attempt(callable $change, string $field = 'file'): void
    {
        try {
            $change();
        } catch (InvalidArgumentException|KycIncomplete $refused) {
            throw ValidationException::withMessages([$field => $refused->getMessage()]);
        }
    }

    protected function record(Request $request, string $action, KycSubmission|SupplierKycSubmission $round, string $module, ?int $accountId): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $this->actor($request)->id,
            auditableType: $round::class,
            auditableId: $round->getKey(),
            reason: $this->reason(),
            accountId: $accountId,
            module: $module,
        ));
    }

    /** What the audit log says about every change made here. */
    protected function reason(): string
    {
        return __('kyc.manage.audit_reason');
    }

    protected function actor(Request $request): User
    {
        $actor = $request->user();

        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    /**
     * @return array{batches: list<array<string, mixed>>, can_choose_batch: bool, consequences: list<array<string, mixed>>}
     */
    private function requestOptions(BusinessAccount $account, User $viewer): array
    {
        $options = app(KycUpdateRequestOptions::class)->forAccount($account, $viewer);

        return [
            'batches' => $options['batches'],
            'can_choose_batch' => $options['can_choose_batch'],
            'consequences' => $options['consequences'],
        ];
    }
}
