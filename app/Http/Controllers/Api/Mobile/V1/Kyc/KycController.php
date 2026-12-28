<?php

namespace App\Http\Controllers\Api\Mobile\V1\Kyc;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Kyc\Actions\OpenKycDraft;
use App\Domain\Kyc\Actions\SendKycSection;
use App\Domain\Kyc\Actions\SubmitKyc;
use App\Domain\Kyc\Batch\KycSectionRefused;
use App\Domain\Kyc\Batch\PartnerKycRound;
use App\Domain\Kyc\Exceptions\KycIncomplete;
use App\Domain\Kyc\KycDocumentStore;
use App\Domain\Kyc\Models\KycDocumentType;
use App\Domain\Kyc\Queries\ApplicantKycHistory;
use App\Domain\Notification\Enums\StaffQueue;
use App\Http\Controllers\Api\Mobile\V1\Kyc\Concerns\PresentsKycForm;
use App\Http\Controllers\Api\Mobile\V1\MobileController;
use App\Http\Requests\Mobile\Kyc\StoreKycDocumentRequest;
use App\Http\Requests\Mobile\Kyc\SubmitKycRequest;
use App\Http\Resources\Mobile\Kyc\KycFormResource;
use App\Support\Localization\InternationalMobile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The applicant's KYC (§7). Open before activation (§5.4).
 *
 * The account always comes from the signed-in person's membership, never from
 * the URL, so there is no identifier here to substitute for somebody else's
 * (§31.3). Uploads land one at a time: a form can carry six documents, and
 * making someone re-pick all of them because the last was too large is the
 * fastest way to lose them.
 */
class KycController extends MobileController
{
    use PresentsKycForm;
    use ResolvesBusinessAccount;

    /**
     * KYC form
     *
     * Opens (or returns) the account's draft round and everything the form needs:
     * the grouped `batch` form for a round on a batch version, or the flat
     * `requirements` list for an earlier one, what has already been supplied, the
     * round's status and deadline, and the reviewer's feedback when it was sent back.
     */
    public function show(Request $request, OpenKycDraft $openDraft): KycFormResource
    {
        $account = $this->businessAccountFor($request);

        return $this->kycForm($account, $openDraft->handle($account));
    }

    /**
     * KYC history
     *
     * Every round the account has had, newest first, with each requirement's state
     * and only the feedback that was written to the applicant. `verifications`
     * (added 2026-12-18) is what the web history shows: one entry per
     * verification — "Identity Verification", "Business Verification" — naming
     * the document given, with `status` one of verified, accepted, sent_back,
     * supplied, outstanding, not_supplied. `kind` is identity, business or
     * other, for its icon; `feedback` is what was written about that one.
     *
     * @response array{data: list<array{id: string, status: string, status_label: string, status_tone: string, is_editable: bool, opened_at: string|null, submitted_at: string|null, reviewed_at: string|null, deadline_at: string|null, days_remaining: int|null, is_overdue: bool, was_requested: bool, instructions: string|null, requirements: list<array{key: string, name: string, instructions: string|null, is_required: bool, status: string}>, verifications: list<array{key: string, name: string, kind: string, detail: string|null, is_required: bool, status: string, feedback: list<string>}>, feedback: list<array{outcome: string, feedback: string, at: string}>}>}
     */
    public function history(Request $request, ApplicantKycHistory $history): JsonResponse
    {
        return new JsonResponse(['data' => $history->forAccount($this->businessAccountFor($request))]);
    }

    /**
     * Attach a document or value
     *
     * For a round on the earlier flat list: one file (`multipart/form-data`) and/or
     * one typed value for a requirement. Answers with the refreshed form. A round on
     * a batch version refuses with `422` and uses the `evidence` endpoints instead;
     * so does a round that is with a reviewer. A file that is the wrong type or too
     * large is a `422` on `file` naming the accepted formats and the limit.
     */
    public function storeDocument(
        StoreKycDocumentRequest $request,
        OpenKycDraft $openDraft,
        KycDocumentStore $store,
    ): KycFormResource {
        $account = $this->businessAccountFor($request);
        $validated = $request->validated();

        $submission = $openDraft->handle($account);

        if ($submission->kyc_batch_version_id !== null) {
            throw ValidationException::withMessages(['file' => __('kyc.batch.refused.use_new_form')]);
        }

        if (! $submission->status->isEditable()) {
            throw ValidationException::withMessages([
                'file' => 'This submission is being reviewed and cannot be changed.',
            ]);
        }

        $type = KycDocumentType::query()
            ->where('key', $validated['document_type'])
            ->forAccounts()
            ->active()
            ->firstOrFail();

        if ($request->hasFile('file')) {
            try {
                $store->store($submission, $type, $request->file('file'));
            } catch (\InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['file' => $exception->getMessage()]);
            }
        }

        if (filled($validated['value'] ?? null)) {
            $submission->fields()->updateOrCreate(
                ['kyc_document_type_id' => $type->id],
                ['value' => $validated['value']],
            );
        }

        return $this->kycForm($account, $submission->refresh());
    }

    /**
     * Submit for review
     *
     * Sends one section (`section`: a group's key) for review, or with no
     * section every section that is ready and then the round (D110). An
     * incomplete section or round is a `422` on `submission` saying what is
     * missing. A round on a batch version also needs `confirm: true`. Answers
     * with the refreshed form: each group's `section` says where it stands.
     */
    public function submit(
        SubmitKycRequest $request,
        OpenKycDraft $openDraft,
        SubmitKyc $submit,
        SendKycSection $sendSection,
        KycDocumentStore $store,
    ): KycFormResource {
        $account = $this->businessAccountFor($request);

        $submission = $openDraft->handle($account);

        if ($submission->kyc_batch_version_id !== null && ! $request->boolean('confirm')) {
            throw ValidationException::withMessages(['confirm' => __('validation.accepted', ['attribute' => 'confirm'])]);
        }

        // The country that issued the document (D39): any ISO code from
        // `dialling_codes` on `GET /register/options`; defaults to the country
        // of residence when not sent.
        if ($request->filled('issuing_country')) {
            $request->merge(['issuing_country' => strtoupper(trim((string) $request->input('issuing_country')))]);
        }

        $issuing = $request->validate([
            'issuing_country' => ['nullable', 'string', 'size:2', Rule::in(array_keys(app(InternationalMobile::class)->codes()))],
        ])['issuing_country'] ?? $account->owner?->country;

        if ($submission->status->isEditable() && $issuing !== null) {
            $submission->forceFill(['issuing_country' => strtoupper($issuing)])->save();
        }

        try {
            $sendSection->handle(
                new PartnerKycRound($submission, $store),
                $request->validated('section'),
                StaffQueue::Kyc,
                $submission,
                fn () => $submit->handle($submission),
                $request->user()?->id,
            );
        } catch (KycIncomplete|KycSectionRefused $exception) {
            throw ValidationException::withMessages(['submission' => $exception->getMessage()]);
        }

        return $this->kycForm($account, $submission->refresh());
    }
}
