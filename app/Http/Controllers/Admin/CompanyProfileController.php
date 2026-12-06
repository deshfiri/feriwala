<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Settings\CompanyProfile;
use App\Domain\Settings\Policies\BrandingPolicy;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Banij's company details, as its invoices and receipts print them
 * (Admin → Settings → Company details).
 *
 * Behind the same `system.manage_settings` permission as Branding: both decide
 * how Banij presents itself on paper and on screen.
 */
class CompanyProfileController extends Controller
{
    public function __construct(
        protected CompanyProfile $company,
    ) {}

    public function edit(Request $request): Response
    {
        $this->authorizeManager($request);

        return Inertia::render('admin/company-profile', [
            'company' => $this->company->stored(),
            'fallback' => [
                'name' => (string) config('app.name'),
            ],
            'limits' => CompanyProfile::FIELDS,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $actor = $this->authorizeManager($request);

        $rules = [];

        foreach (CompanyProfile::FIELDS as $field => $max) {
            $rules[$field] = ['nullable', 'string', 'max:'.$max];
        }

        $rules['legal_name'] = ['required', 'string', 'max:'.CompanyProfile::FIELDS['legal_name']];
        $rules['trading_name'] = ['required', 'string', 'max:'.CompanyProfile::FIELDS['trading_name']];
        $rules['email'][] = 'email';
        $rules['website'][] = 'url:http,https';

        /** @var array<string, string|null> $validated */
        $validated = $request->validate($rules);

        $this->company->update($validated, $actor);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('settings.company.saved')]);

        return back();
    }

    protected function authorizeManager(Request $request): User
    {
        $actor = $request->user();

        abort_unless($actor instanceof User && BrandingPolicy::canManage($actor), 403);

        return $actor;
    }
}
