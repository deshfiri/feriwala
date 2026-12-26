<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\StaffEnteredDetail;
use App\Domain\Kyc\Queries\SubmittedKyc;
use App\Domain\Supplier\Models\Supplier;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Reveals a number staff typed in by hand (D134), as a KYC number is revealed:
 * only to whoever may see sensitive KYC values, every reading recorded.
 */
class StaffEnteredDetailController extends Controller
{
    public function partner(Request $request, BusinessAccount $account, string $field, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('view', $account);

        return $this->reveal($request, $account, $field, $audit);
    }

    public function vendor(Request $request, Supplier $supplier, string $field, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('view', $supplier);

        return $this->reveal($request, $supplier, $field, $audit);
    }

    protected function reveal(Request $request, BusinessAccount|Supplier $subject, string $field, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('viewSensitive', KycBatch::class);
        abort_unless(in_array($field, SubmittedKyc::CARD_FIELDS, true), 404);

        $detail = StaffEnteredDetail::query()
            ->where($subject instanceof BusinessAccount ? 'business_account_id' : 'supplier_id', $subject->id)
            ->where('field', $field)
            ->firstOrFail();

        $audit->handle((new AuditEntry(
            action: $subject instanceof BusinessAccount ? 'account.entered_detail_viewed' : 'supplier.entered_detail_viewed',
            actorId: $request->user()?->id,
            auditableType: $subject::class,
            auditableId: $subject->id,
            after: ['field' => $field],
            accountId: $subject instanceof BusinessAccount ? $subject->id : null,
            module: $subject instanceof BusinessAccount ? 'account' : 'supplier',
        ))->withContext($request));

        return response()->json(['value' => $detail->value])->header('Cache-Control', 'no-store, private');
    }
}
