<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Package\Actions\RemoveOnboardingPackage;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\UserPackage;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use InvalidArgumentException;

/**
 * Taking away the package of a partner still being set up (D109), so another
 * can be assigned. The same authority as assigning one: the package policy's.
 * An activated partner's package is never removed here.
 */
class PackageRemovalController extends Controller
{
    public function __invoke(Request $request, BusinessAccount $account, RemoveOnboardingPackage $remove): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        /** @var UserPackage|null $current */
        $current = UserPackage::query()
            ->where('business_account_id', $account->id)
            ->whereIn('status', [UserPackageStatus::PendingPayment, ...UserPackageStatus::entitling()])
            ->with('package')
            ->latest('id')
            ->first();

        abort_if($current?->package === null, 404);

        Gate::authorize('assign', $current->package);

        $actor = $request->user();
        abort_if(! $actor instanceof User, 403);

        try {
            $remove->handle($account, $actor, $validated['reason']);
        } catch (InvalidArgumentException $refused) {
            throw ValidationException::withMessages(['reason' => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('package.remove.done')]);

        return back();
    }
}
