<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Website\Actions\ConfigureStorefrontPolicies;
use App\Domain\Website\StorefrontPolicies;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The policy pages every storefront shows — one wording for all websites.
 *
 * `website.manage_settings`, the same right as the platform's website price
 * rules: a change here reaches every shop at once.
 */
class StorefrontPoliciesController extends Controller
{
    public function __construct(protected StorefrontPolicies $policies) {}

    public function index(): Response
    {
        Gate::authorize($this->ability());

        return Inertia::render('admin/storefront-policies', [
            'policies' => $this->policies->all(),
            'pages' => StorefrontPolicies::PAGES,
            'locales' => StorefrontPolicies::LOCALES,
            'max_length' => StorefrontPolicies::MAX_LENGTH,
        ]);
    }

    public function update(Request $request, ConfigureStorefrontPolicies $configure): RedirectResponse
    {
        Gate::authorize($this->ability());

        $actor = $request->user();

        abort_if(! $actor instanceof User, 403);

        $configure->handle($actor, $request->validate(StorefrontPolicies::rules()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('website.storefront_policies.saved')]);

        return back();
    }

    protected function ability(): string
    {
        return PermissionCatalogue::name(PermissionModule::Website, PermissionAction::ManageSettings);
    }
}
