<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Kyc\Actions\BuildBatchDefinition;
use App\Domain\Kyc\Batch\AssignKycBatch;
use App\Domain\Kyc\Batch\KycRoundDefinition;
use App\Domain\Kyc\Enums\KycAudience;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Supplier\Models\Supplier;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Which KYC a new Supplier will be asked for, while staff are still filling in
 * Add Supplier: the batch picked by the same rules that pin a real round
 * ({@see AssignKycBatch::forSupplier()}), for the business type and country
 * typed so far, and what it asks for in its published version.
 *
 * Read-only and about the batch only: nothing here is about a person.
 */
class SupplierKycPreviewController extends Controller
{
    public function __invoke(Request $request, AssignKycBatch $assign, BuildBatchDefinition $definitions): JsonResponse
    {
        Gate::authorize('create', Supplier::class);

        $validated = $request->validate([
            'business_type' => ['nullable', 'string', 'max:40'],
            'country_code' => ['nullable', 'string', 'size:2'],
        ]);

        $scoped = $assign->scopedForSupplier($validated['business_type'] ?? null, $validated['country_code'] ?? null);
        $batch = $scoped ?? $assign->defaultFor(KycAudience::Supplier);

        if ($batch === null) {
            return response()->json(['batch' => null, 'source' => null, 'groups' => []]);
        }

        $definition = $this->definition($batch, $definitions);

        return response()->json([
            'batch' => [
                'name' => KycRoundDefinition::localized($definition['batch'] ?? [], 'name') ?: $batch->name,
                'description' => KycRoundDefinition::localized($definition['batch'] ?? [], 'description') ?: null,
            ],
            // Picked by a business-type or country rule, or the default.
            'source' => $scoped !== null ? 'rule' : 'default',
            'groups' => array_map(fn (array $group) => [
                'name' => KycRoundDefinition::localized($group, 'name'),
                'rule' => $group['rule'],
                'minimum' => $group['minimum'],
                'required' => (bool) $group['required'],
                'requirements' => array_map(fn (array $requirement) => [
                    'name' => KycRoundDefinition::localized($requirement, 'name'),
                    'required' => (bool) $requirement['required'],
                ], $group['requirements']),
            ], $definition['groups'] ?? []),
        ]);
    }

    /**
     * What applicants meet: the newest published version. A batch carried over
     * from before versions existed is read as it stands, which is what its
     * first round would publish.
     *
     * @return array<string, mixed>
     */
    private function definition(KycBatch $batch, BuildBatchDefinition $definitions): array
    {
        return $batch->latestVersion()->definition ?? $definitions->handle($batch);
    }
}
