<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\StoreUpdate\Actions\ManageStoreRollout;
use App\Domain\StoreUpdate\Exceptions\StoreUpdateRefused;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Queries\WebsiteOverview;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * A partner's own store and new storefront versions (D51): take the newest
 * released version now, and choose whether new ones are installed by themselves.
 * Only released versions — never one still being tried.
 */
class WebsiteStoreUpdateController extends Controller
{
    use ResolvesBusinessAccount;

    public function __construct(
        protected WebsiteOverview $overview,
        protected ManageStoreRollout $manage,
    ) {}

    public function update(Request $request, string $website): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        try {
            $this->manage->updateOwn($record, $this->person($request));
        } catch (StoreUpdateRefused $refused) {
            throw ValidationException::withMessages(['store_update' => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('store_updates.partner.started')]);

        return back();
    }

    public function auto(Request $request, string $website): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $enabled = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];
        $this->manage->setAutoUpdate([$record->id], $enabled, $this->person($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('store_updates.partner.'.($enabled ? 'auto_on' : 'auto_off'))]);

        return back();
    }

    protected function websiteFor(Request $request, string $website): Website
    {
        $record = $this->overview->findForAccount($this->businessAccountFor($request), $website);

        abort_if($record === null, 404);

        return $record;
    }

    protected function person(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
}
