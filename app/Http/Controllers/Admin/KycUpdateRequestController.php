<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Kyc\Actions\RequestKycUpdate;
use App\Domain\Kyc\Enums\KycConsequence;
use App\Domain\Kyc\Exceptions\InvalidKycBatch;
use App\Domain\Kyc\Exceptions\InvalidKycRequestItems;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycSubmission;
use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Asking a trading business for fresh KYC (§7.2).
 *
 * Its own controller rather than another verb on the review queue: the subject
 * is the **account**, not a submission, and there is no submission to act on
 * until this creates one. Hanging it off `admin/kyc/{submission}` would mean
 * naming a round that has nothing to do with the request.
 */
class KycUpdateRequestController extends Controller
{
    public function __invoke(
        Request $request,
        BusinessAccount $account,
        RequestKycUpdate $requestUpdate,
    ): RedirectResponse {
        Gate::authorize('requestUpdate', [KycSubmission::class, $account]);

        $validated = $request->validate([
            // Internal: why we asked. Never shown to the account holder.
            'reason' => ['required', 'string', 'max:1000'],

            // What they are told to do. Required, because "update your KYC"
            // with no explanation produces the same documents back.
            'instructions' => ['required', 'string', 'max:1000'],

            // §7.2 offers a deadline beside the standing window — "within seven
            // days" is a different instruction from the configured default.
            'deadline' => ['nullable', 'date', 'after:today'],

            /*
             * Which documents to ask for. Absent means everything that applies
             * to this account, which is the common case; a present-but-empty
             * array is a request for nothing and is refused by the action rather
             * than quietly widened back to everything.
             */
            'document_type_ids' => ['sometimes', 'array'],
            'document_type_ids.*' => ['string', 'max:26'],

            /*
             * Which verifications to ask for again: identity as one, each
             * business document on its own, as the batch offers them. Absent
             * asks for the whole batch. Checked against the batch by the action.
             */
            'items' => ['sometimes', 'array', 'max:50'],
            'items.*' => ['string', 'max:120'],

            /*
             * What this costs the business while the round is open (§7.4).
             *
             * Absent means none, which is the safe default and the common
             * case: §7.4 *offers* consequences rather than requiring them, and
             * a business that has done nothing wrong keeps trading while it
             * answers. Only the values the enum declares are accepted — an
             * unrecognised one is a rejected form, never a round that silently
             * carries a restriction nobody chose.
             */
            'consequences' => ['sometimes', 'array'],
            'consequences.*' => [Rule::enum(KycConsequence::class)],

            // The batch template the round opens against (D30). Absent means the
            // default for Partners, or the earlier flow when there is none.
            'batch' => ['nullable', 'string', Rule::exists(KycBatch::class, 'public_id')],
        ]);

        $batch = filled($validated['batch'] ?? null)
            ? KycBatch::query()->where('public_id', $validated['batch'])->first()
            : null;

        // Choosing the template is its own permission, beyond asking for an update.
        if ($batch !== null) {
            Gate::authorize('assign', KycBatch::class);
        }

        /** @var User $actor */
        $actor = $request->user();

        try {
            $requestUpdate->handle(
                account: $account,
                requestedBy: $actor,
                reason: $validated['reason'],
                instructions: $validated['instructions'],
                deadline: isset($validated['deadline'])
                    ? CarbonImmutable::parse($validated['deadline'])
                    : null,
                documentTypeIds: $validated['document_type_ids'] ?? null,
                consequences: isset($validated['consequences'])
                    ? array_map(
                        static fn (string $value): KycConsequence => KycConsequence::from($value),
                        $validated['consequences'],
                    )
                    : null,
                batch: $batch,
                items: isset($validated['items']) ? array_values($validated['items']) : null,
            );
        } catch (InvalidKycRequestItems $exception) {
            // Shown beside the list of verifications it was about.
            throw ValidationException::withMessages(['items' => $exception->getMessage()]);
        } catch (InvalidKycBatch $exception) {
            // The chosen batch could never be completed as it stands.
            throw ValidationException::withMessages(['batch' => $exception->problems]);
        } catch (InvalidArgumentException $exception) {
            // A round already in progress is a rejected form, not a 500.
            throw ValidationException::withMessages(['reason' => $exception->getMessage()]);
        }

        return back()->with('success', __('kyc.request.requested'));
    }
}
