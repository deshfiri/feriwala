<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Account\Actions\ManagePasswordSetup;
use App\Domain\Account\Actions\VerifyContactManually;
use App\Domain\Account\ContactVerification\ChangedContact;
use App\Domain\Account\ContactVerification\ManualCheckMethod;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Kyc\Actions\SaveStaffEnteredDetails;
use App\Domain\Kyc\Actions\UploadKycDocumentOnBehalf;
use App\Domain\Kyc\Exceptions\KycUploadRefused;
use App\Domain\Kyc\Queries\SubmittedKyc;
use App\Domain\Supplier\Actions\CreateManagedSupplier;
use App\Domain\Supplier\Actions\DeactivateSupplier;
use App\Domain\Supplier\Actions\ReopenSupplier;
use App\Domain\Supplier\Actions\SetSupplierPasswordByStaff;
use App\Domain\Supplier\Actions\UpdateSupplierProfileByStaff;
use App\Domain\Supplier\Enums\SupplierBusinessType;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierDraft;
use App\Domain\Supplier\SupplierPlaces;
use App\Domain\Supplier\SupplierProfile;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Localization\Countries;
use App\Support\Localization\InternationalMobile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Staff opening a Supplier account on a Supplier's behalf, and managing its
 * password-setup invitation (the Supplier guard's own broker and table).
 */
class ManagedSupplierController extends Controller
{
    public function create(Request $request): Response
    {
        Gate::authorize('create', Supplier::class);

        $draft = $request->filled('draft')
            ? SupplierDraft::query()->where('public_id', (string) $request->query('draft'))->firstOrFail()
            : null;

        return Inertia::render('admin/suppliers/create', [
            ...$this->formOptions(),
            'draft' => $draft === null ? null : [
                'id' => $draft->public_id,
                'data' => $draft->data,
                // The Banij addresses it holds, as the fields reopen them (D128).
                'places' => array_map(
                    fn (string $block) => app(SupplierPlaces::class)->draftForm($draft->data[$block.'_place'] ?? null),
                    array_combine(array_keys(SupplierPlaces::BLOCKS), array_keys(SupplierPlaces::BLOCKS)),
                ),
                'updated_at' => $draft->updated_at->toIso8601String(),
                'updated_by' => $draft->updatedBy?->name,
            ],
        ]);
    }

    /**
     * Creates the account, or keeps what was typed as a draft to finish later
     * (`save_as_draft`). A draft never holds a password.
     */
    public function store(Request $request, CreateManagedSupplier $create): RedirectResponse
    {
        Gate::authorize('create', Supplier::class);

        $draft = $request->filled('draft')
            ? SupplierDraft::query()->where('public_id', (string) $request->input('draft'))->firstOrFail()
            : null;

        if ($request->boolean('save_as_draft')) {
            $draft = $this->saveDraft($request, $draft);

            return to_route('admin.suppliers.create', ['draft' => $draft->public_id])
                ->with('success', __('supplier.onboarding.draft_saved'));
        }

        // The business address in the Banij format (D128), the warehouse too
        // when given; kept in the new vendor's address book.
        $places = app(SupplierPlaces::class);
        $given = $places->read($request->all(), ['business_address']);
        $input = $request->only([
            ...SupplierProfile::FIELDS,
            ...array_values(SupplierProfile::PHONES),
            'password_mode', 'password', 'password_confirmation', 'must_change_password', 'reason',
        ]);

        foreach ($given as $block => $place) {
            $input[$block] = $places->preview($place);
        }

        $supplier = DB::transaction(function () use ($request, $create, $input, $draft, $places, $given): Supplier {
            $supplier = $create->handle($this->actor($request), $input, $draft);
            $places->save($supplier, $given);

            return $supplier;
        });

        return to_route('admin.suppliers.show', $supplier)
            ->with('success', __('managed_accounts.created'));
    }

    public function destroyDraft(Request $request, SupplierDraft $draft, RecordAuditLog $audit): RedirectResponse
    {
        Gate::authorize('create', Supplier::class);

        $audit->handle(new AuditEntry(
            action: 'supplier.draft_deleted',
            actorId: $this->actor($request)->id,
            auditableType: SupplierDraft::class,
            auditableId: $draft->id,
            before: ['business_name' => $draft->business_name],
            module: 'supplier',
        ));

        $draft->delete();

        return to_route('admin.suppliers.index', ['view' => 'drafts'])
            ->with('success', __('supplier.onboarding.draft_deleted'));
    }

    public function updateDetails(Request $request, Supplier $supplier, UpdateSupplierProfileByStaff $update, SupplierPlaces $places, SubmittedKyc $submittedKyc, UploadKycDocumentOnBehalf $kycOnBehalf, SaveStaffEnteredDetails $enteredDetails): RedirectResponse
    {
        Gate::authorize('update', $supplier);

        $emailWas = $supplier->email;

        // Whoever holds the sign-in email can set a new password, so changing it
        // asks for the same right as setting one (D163).
        if ($request->filled('email') && ChangedContact::differs($emailWas, $request->string('email')->toString())) {
            Gate::authorize('manageCredentials', $supplier);
        }

        // A missing KYC number (or the date of birth given with the identity
        // document) typed in here goes into their KYC while the round that
        // asks it is open (D133); otherwise it is kept as typed in by staff
        // (D134). One the KYC already holds stays as it is.
        $typed = SubmittedKyc::typed($submittedKyc->targetsForSupplier($supplier), (array) $request->input('kyc', []), $request->input('kyc.id_document'));
        $kycValues = [];

        foreach ($typed['kyc'] as $each) {
            $kycValues[$each['target']] = ['field' => $each['field'], 'value' => $each['value']];
        }

        // Addresses in the Banij format (D128): a block left empty keeps the
        // address as it is, an older text one included.
        $given = $places->read($request->all());
        $input = $request->only([
            ...SupplierProfile::FIELDS,
            ...array_values(SupplierProfile::PHONES),
            'reason',
        ]);

        // Each card's pop-up sends only its own fields (D130): whatever it
        // leaves out stays exactly as it is on record.
        // Those are kept, not checked again: a field empty on record (an older
        // vendor with no business type) must not stop another card's save.
        $kept = [];

        foreach (SupplierProfile::FIELDS as $field) {
            if (! array_key_exists($field, $input)) {
                $input[$field] = $supplier->getAttribute($field);
                $kept[] = $field;
            }
        }

        foreach ($given as $block => $place) {
            $input[$block] = $places->preview($place);
            $kept = array_values(array_diff($kept, [$block]));
        }

        DB::transaction(function () use ($request, $supplier, $update, $input, $kept, $places, $given, $kycValues, $kycOnBehalf, $typed, $enteredDetails): void {
            $update->handle($this->actor($request), $supplier, $input, $kept);
            $places->save($supplier->refresh(), $given);

            if ($kycValues !== []) {
                try {
                    $kycOnBehalf->forSupplierMany($supplier, $this->actor($request), [], (string) $input['reason'], values: array_map(fn (array $each) => $each['value'], $kycValues));
                } catch (InvalidArgumentException $refused) {
                    $field = $refused instanceof KycUploadRefused ? ($kycValues[$refused->target]['field'] ?? array_values($kycValues)[0]['field']) : array_values($kycValues)[0]['field'];

                    throw ValidationException::withMessages(['kyc.'.$field => $refused->getMessage()]);
                }
            }

            $enteredDetails->handle($this->actor($request), $supplier, $typed['manual'], $typed['document'], (string) $input['reason']);
        });

        $supplier->refresh();
        $linkSent = ChangedContact::differs($emailWas, $supplier->email) && ! $supplier->hasVerifiedEmail();

        return back()->with('success', __($linkSent ? 'account.profile_edit.saved_link_sent' : 'account.profile_edit.saved'));
    }

    /**
     * Setting the password (handed over in person) or only requiring a new one
     * at the next sign-in.
     */
    public function setPassword(Request $request, Supplier $supplier, SetSupplierPasswordByStaff $set): RedirectResponse
    {
        Gate::authorize('manageCredentials', $supplier);

        $validated = $request->validate([
            'password' => [Rule::requiredIf(! $request->boolean('only_require_change')), 'nullable', 'string', 'confirmed', Password::defaults()],
            'must_change_password' => ['boolean'],
            'only_require_change' => ['boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $onlyRequire = (bool) ($validated['only_require_change'] ?? false);

        $set->handle(
            $this->actor($request),
            $supplier,
            $onlyRequire ? null : $validated['password'],
            $onlyRequire || (bool) ($validated['must_change_password'] ?? true),
            $validated['reason'],
        );

        return back()->with('success', __($onlyRequire ? 'supplier.onboarding.change_required' : 'managed_accounts.password_set'));
    }

    public function deactivate(Request $request, Supplier $supplier, DeactivateSupplier $deactivate): RedirectResponse
    {
        Gate::authorize('deactivate', $supplier);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->guard(fn () => $deactivate->handle($supplier, $this->actor($request)->id, $validated['reason'], $validated['note'] ?? null));

        return back()->with('success', __('account.closure.closed'));
    }

    /**
     * Open a closed vendor account again (D148), at the status it was closed from.
     */
    public function reopen(Request $request, Supplier $supplier, ReopenSupplier $reopen): RedirectResponse
    {
        Gate::authorize('reopen', $supplier);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $status = null;

        $this->guard(function () use (&$status, $reopen, $supplier, $request, $validated) {
            $status = $reopen->handle($supplier, $this->actor($request)->id, $validated['reason'], $validated['note'] ?? null)->status;
        });

        return back()->with('success', __('account.closure.reopened', ['status' => $status?->label()]));
    }

    public function storeNote(Request $request, Supplier $supplier): RedirectResponse
    {
        Gate::authorize('update', $supplier);

        $validated = $request->validate(['body' => ['required', 'string', 'max:5000']]);

        $supplier->notes()->create([
            'author_id' => $this->actor($request)->id,
            'body' => $validated['body'],
            'created_at' => now(),
        ]);

        return back()->with('success', __('supplier.onboarding.note_saved'));
    }

    /**
     * The choices the create and edit forms offer.
     *
     * @return array<string, mixed>
     */
    public static function formOptions(): array
    {
        return [
            'dialling_codes' => app(InternationalMobile::class)->options(),
            'countries' => app(Countries::class)->options(),
            'business_types' => SupplierBusinessType::options(),
        ];
    }

    protected function saveDraft(Request $request, ?SupplierDraft $draft): SupplierDraft
    {
        $data = collect($request->only([...SupplierProfile::FIELDS, ...array_values(SupplierProfile::PHONES), 'reason']))
            ->map(fn ($value) => is_string($value) ? mb_substr($value, 0, 2000) : $value)
            ->filter(fn ($value) => is_string($value) && $value !== '')
            ->all();

        $actor = $this->actor($request);

        $draft ??= new SupplierDraft(['created_by' => $actor->id]);
        $draft->fill([
            'business_name' => isset($data['business_name']) ? mb_substr($data['business_name'], 0, 255) : null,
            'contact_person_name' => isset($data['contact_person_name']) ? mb_substr($data['contact_person_name'], 0, 255) : null,
            // With the Banij addresses as typed so far (D128).
            'data' => [...$data, ...app(SupplierPlaces::class)->forDraft($request->all())],
            'updated_by' => $actor->id,
        ])->save();

        return $draft;
    }

    public function sendSetupLink(Request $request, Supplier $supplier, ManagePasswordSetup $setup): RedirectResponse
    {
        Gate::authorize('manageCredentials', $supplier);

        $validated = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        $this->guard(fn () => $setup->issue($supplier, ManagePasswordSetup::SUPPLIERS, $this->actor($request), $validated['reason']));

        return back()->with('success', __('managed_accounts.link_sent'));
    }

    public function revokeSetupLink(Request $request, Supplier $supplier, ManagePasswordSetup $setup): RedirectResponse
    {
        Gate::authorize('manageCredentials', $supplier);

        $validated = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        $this->guard(fn () => $setup->revoke($supplier, ManagePasswordSetup::SUPPLIERS, $this->actor($request), $validated['reason']));

        return back()->with('success', __('managed_accounts.link_revoked'));
    }

    public function verifyContact(Request $request, Supplier $supplier, VerifyContactManually $verify): RedirectResponse
    {
        Gate::authorize('verifyChannel', [$supplier, (string) $request->input('channel')]);

        $validated = $request->validate([
            'channel' => ['required', Rule::in([VerifyContactManually::EMAIL, VerifyContactManually::MOBILE])],
            'reason' => ['required', 'string', 'max:1000'],
            // How the person was checked instead of a code. Optional for older
            // screens; the new verification dialog always sends it.
            'check_method' => ['nullable', Rule::enum(ManualCheckMethod::class)],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'evidence' => ['nullable', 'file', 'max:10240', 'mimes:jpg,jpeg,png,webp,pdf'],
            'confirm' => ['sometimes', 'accepted'],
        ]);

        $this->guard(fn () => $verify->handle(
            $this->actor($request),
            $supplier,
            $validated['channel'],
            $validated['reason'],
            isset($validated['check_method']) ? ManualCheckMethod::from($validated['check_method']) : null,
            $validated['remarks'] ?? null,
            $request->file('evidence'),
        ));

        return back()->with('success', __('managed_accounts.verified'));
    }

    protected function guard(callable $change): void
    {
        try {
            $change();
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['reason' => $exception->getMessage()]);
        }
    }

    protected function actor(Request $request): User
    {
        $user = $request->user();

        abort_if(! $user instanceof User, 403);

        return $user;
    }
}
