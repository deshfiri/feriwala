<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Kyc\Actions\ConfigureKycExpiry;
use App\Domain\Kyc\KycExpirySettings;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → KYC: whether a document is asked for again once it expires, and
 * which documents that covers (D111), and whether a document made required is
 * asked of accounts verified without it (D114). Project Owner, 2026-12-23.
 */
class KycSettingsController extends Controller
{
    public function index(Request $request, KycExpirySettings $expiry): Response
    {
        $actor = $this->actor($request);

        abort_unless($actor->can(PermissionCatalogue::name(PermissionModule::Kyc, PermissionAction::ManageSettings)), 403);

        return Inertia::render('admin/kyc-settings', [
            'settings' => [
                'asks_again' => $expiry->asksAgain(),
                'documents' => $expiry->documents(),
                'newly_required' => $expiry->asksForNewlyRequired(),
            ],
            'documents' => array_map(
                fn (string $document) => ['value' => $document, 'label' => __('kyc.expiry.names.'.str_replace(' ', '_', mb_strtolower($document)))],
                KycExpirySettings::EXPIRING,
            ),
            'can' => ['manage' => true],
        ]);
    }

    public function update(Request $request, ConfigureKycExpiry $configure): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless($actor->can(PermissionCatalogue::name(PermissionModule::Kyc, PermissionAction::ManageSettings)), 403);

        $validated = $request->validate([
            'asks_again' => ['required', 'boolean'],
            // Nothing ticked arrives as an empty value: no documents.
            'documents' => ['nullable', 'array'],
            'documents.*' => ['string', Rule::in(KycExpirySettings::EXPIRING)],
        ]);

        $configure->handle($actor, (bool) $validated['asks_again'], array_values($validated['documents'] ?? []));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('kyc.expiry.saved')]);

        return back();
    }

    /** Whether a document made required is asked of verified accounts (D114). */
    public function updateNewlyRequired(Request $request, ConfigureKycExpiry $configure): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless($actor->can(PermissionCatalogue::name(PermissionModule::Kyc, PermissionAction::ManageSettings)), 403);

        $validated = $request->validate(['newly_required' => ['required', 'boolean']]);

        $configure->newlyRequired($actor, (bool) $validated['newly_required']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('kyc.expiry.saved')]);

        return back();
    }

    protected function actor(Request $request): User
    {
        $actor = $request->user();

        abort_if(! $actor instanceof User, 403);

        return $actor;
    }
}
