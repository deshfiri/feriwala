<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Kyc\Enums\KycConsequence;
use App\Domain\Kyc\Exceptions\InvalidKycBatch;
use App\Domain\Kyc\Exceptions\InvalidKycRequestItems;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Supplier\Actions\RequestSupplierKycUpdate;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierKycSubmission;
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
 * Staff ask an active Vendor to verify part of their KYC again, from the
 * Vendor's page, exactly as they ask a Partner ({@see KycUpdateRequestController};
 * Project Owner, 2026-12-23; D114): what to ask for, what to tell them, why,
 * by when, and what it costs them meanwhile.
 */
class SupplierKycUpdateRequestController extends Controller
{
    public function __invoke(Request $request, Supplier $supplier, RequestSupplierKycUpdate $requestUpdate): RedirectResponse
    {
        Gate::authorize('requestUpdate', SupplierKycSubmission::class);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'instructions' => ['required', 'string', 'max:1000'],
            'deadline' => ['nullable', 'date', 'after:today'],
            'items' => ['sometimes', 'array', 'max:50'],
            'items.*' => ['string', 'max:120'],
            'consequences' => ['sometimes', 'array'],
            'consequences.*' => [Rule::in(array_map(fn (KycConsequence $one) => $one->value, RequestSupplierKycUpdate::CONSEQUENCES))],
            'batch' => ['nullable', 'string', Rule::exists(KycBatch::class, 'public_id')],
        ]);

        $batch = filled($validated['batch'] ?? null)
            ? KycBatch::query()->where('public_id', $validated['batch'])->first()
            : null;

        // Choosing the set is its own permission, beyond asking.
        if ($batch !== null) {
            Gate::authorize('assign', KycBatch::class);
        }

        /** @var User $actor */
        $actor = $request->user();

        try {
            $requestUpdate->handle(
                $supplier,
                reason: $validated['reason'],
                instructions: $validated['instructions'],
                items: isset($validated['items']) ? array_values($validated['items']) : null,
                batch: $batch,
                requestedBy: $actor,
                deadline: isset($validated['deadline']) ? CarbonImmutable::parse($validated['deadline']) : null,
                consequences: isset($validated['consequences'])
                    ? array_map(fn (string $value) => KycConsequence::from($value), $validated['consequences'])
                    : null,
            );
        } catch (InvalidKycRequestItems $exception) {
            throw ValidationException::withMessages(['items' => $exception->getMessage()]);
        } catch (InvalidKycBatch $exception) {
            throw ValidationException::withMessages(['batch' => $exception->problems]);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['reason' => $exception->getMessage()]);
        }

        return back()->with('success', __('kyc.request.requested'));
    }
}
