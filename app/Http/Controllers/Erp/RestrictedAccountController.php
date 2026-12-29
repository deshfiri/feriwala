<?php

namespace App\Http\Controllers\Erp;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Navigation\HomeRoute;
use App\Support\Navigation\RestrictedPanel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * All a suspended or closed partner sees of their panel (D147, D148). Once the
 * account is open again the same address leads home, so a page left open
 * catches up by itself.
 */
class RestrictedAccountController extends Controller
{
    public function __invoke(Request $request, RestrictedPanel $restricted, HomeRoute $home): Response|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $account = $user->businessAccount;
        $restriction = $restricted->for($user);

        if ($account === null || $restriction === null) {
            return redirect()->to($home->urlFor($user));
        }

        return Inertia::render('account-restricted', [
            'restriction' => $restriction,
            'suspended_until' => $account->suspensionEndsAt()?->toIso8601String(),
            'business' => ['name' => $account->name, 'reference' => $account->partner_number],
            'verification_url' => $restricted->verificationUrl($user),
        ]);
    }
}
