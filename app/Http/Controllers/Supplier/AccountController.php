<?php

namespace App\Http\Controllers\Supplier;

use App\Domain\Notification\Actions\MarkNotificationsRead;
use App\Domain\Restriction\RestrictionNotice;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\SupplierNotificationLink;
use App\Domain\Supplier\SupplierPlaces;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireSupplierPassword;
use App\Http\Middleware\SetLocale;
use App\Notifications\Supplier\SupplierLifecycleNotification;
use App\Support\Security\PasskeyList;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

/**
 * A Supplier's own notifications, profile and password (D25). Everything is
 * read from and written to the authenticated Supplier only — no identifier
 * appears in any of these URLs.
 *
 * Email and mobile are not editable here: each is verified, and changing a
 * verified identifier needs its own re-verification flow, which this beta
 * does not build. Bank/payout detail is deliberately not shown on this
 * screen either.
 */
class AccountController extends Controller
{
    public function notifications(Request $request): Response
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        $notifications = $supplier->notifications()->latest()->limit(50)->get()->map(fn ($notification) => [
            'id' => $notification->id,
            // One staff wrote is titled in the language they wrote it in (D157).
            'title' => SupplierLifecycleNotification::line((string) ($notification->data['event'] ?? 'unknown'), 'title', $notification->data['locale'] ?? null),
            'description' => RestrictionNotice::isRestrictionEvent((string) ($notification->data['event'] ?? ''))
                ? (string) RestrictionNotice::description((array) $notification->data)
                : trim(
                    SupplierLifecycleNotification::description((string) ($notification->data['event'] ?? 'unknown'), (array) $notification->data)
                    .(filled($notification->data['reference'] ?? null)
                        ? ' '.__('notification.reference', ['reference' => $notification->data['reference']])
                        : '')
                ),
            // Where this Supplier acts on it: the page it is about (D131).
            'href' => SupplierNotificationLink::for((array) $notification->data),
            'note' => $notification->data['note'] ?? null,
            'read' => $notification->read_at !== null,
            'created_at' => $notification->created_at?->toIso8601String(),
        ]);

        return Inertia::render('supplier/notifications', ['notifications' => $notifications]);
    }

    public function markNotificationsRead(Request $request, MarkNotificationsRead $markRead): RedirectResponse
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        $markRead->all($supplier);

        return back();
    }

    public function markNotificationRead(Request $request, string $notification, MarkNotificationsRead $markRead): RedirectResponse
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        abort_unless($markRead->one($supplier, $notification), 404);

        return back();
    }

    public function profile(Request $request): Response
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        return Inertia::render('supplier/profile', [
            'profile' => [
                'reference' => $supplier->reference,
                'business_name' => $supplier->business_name,
                'contact_person_name' => $supplier->contact_person_name,
                'business_address' => $supplier->business_address,
                // The Banij address behind it (D128); null for an older text one.
                'business_place' => app(SupplierPlaces::class)->forms($supplier)['business_address'],
                'email' => $supplier->email,
                'mobile' => $supplier->mobile,
                'trade_licence_number' => $supplier->trade_licence_number,
                'tax_identification_number' => $supplier->tax_identification_number,
                'locale' => $supplier->locale,
                // Where the vendor stands, beside the card's title, and since when (Settings, 2026-12-27).
                'status' => ['label' => $supplier->status->label(), 'tone' => $supplier->status->tone()],
                'member_since' => $supplier->created_at?->toIso8601String(),
            ],
        ]);
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        $validated = $request->validate([
            'contact_person_name' => ['required', 'string', 'max:255'],
            'locale' => ['required', 'in:en,bn'],
        ]);

        // The business address in the Banij format (D128): asked for only when
        // there is none yet; an older text address stays until one replaces it.
        $places = app(SupplierPlaces::class);
        $given = $places->read($request->all(), blank($supplier->business_address) ? ['business_address'] : []);
        $given = array_intersect_key($given, ['business_address' => true]);

        DB::transaction(function () use ($supplier, $validated, $places, $given): void {
            $supplier->update($validated);
            $supplier->update($places->save($supplier, $given));
        });

        // The language switcher writes the session, which `SetLocale` reads
        // before the saved column — so the choice made here has to reach it.
        $request->session()->put(SetLocale::SESSION_KEY, $validated['locale']);

        return back()->with('success', 'Profile updated.');
    }

    public function security(Request $request): Response
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        // A password staff set for the first sign-in must be replaced first.
        $managesPasskeys = Features::canManagePasskeys() && ! $supplier->must_change_password;

        return Inertia::render('supplier/security', [
            'must_change_password' => $supplier->must_change_password,
            'canManagePasskeys' => $managesPasskeys,
            'passkeys' => $managesPasskeys ? PasskeyList::for($supplier) : [],
        ]);
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        $validated = $request->validate([
            'current_password' => ['required', 'string', 'current_password:supplier'],
            // A new password, not the one staff handed over typed again.
            'password' => ['required', 'string', 'confirmed', 'different:current_password', Password::default()],
        ]);

        $wasRequired = $supplier->must_change_password;

        $supplier->forceFill([
            'password' => $validated['password'],
            'must_change_password' => false,
            'password_changed_at' => now(),
        ])->save();

        // The app's sign-ins were made with the old password: they end with it.
        $supplier->tokens()->delete();

        RequireSupplierPassword::confirm($request, $supplier);

        // After the change a first sign-in asked for, carry on to the panel.
        return ($wasRequired ? redirect()->route('supplier.dashboard') : back())
            ->with('success', __('supplier.security.password_updated'));
    }
}
