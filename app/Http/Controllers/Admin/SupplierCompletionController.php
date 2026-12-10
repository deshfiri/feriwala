<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Supplier\Actions\CompleteSupplierManually;
use App\Domain\Supplier\Models\Supplier;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * "Complete & activate" for a Supplier: the one-click path a Partner account
 * already has ({@see CompleteSupplierManually}).
 *
 * Needs the permission to decide Suppliers, and to verify each contact it
 * would confirm on staff's word, so it never does more than the person
 * pressing it could do one step at a time.
 */
class SupplierCompletionController extends Controller
{
    public function __invoke(Request $request, Supplier $supplier, CompleteSupplierManually $complete): RedirectResponse
    {
        Gate::authorize('decide', Supplier::class);

        foreach ($complete->channelsToConfirm($supplier) as $channel) {
            Gate::authorize('verifyChannel', [$supplier, $channel]);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        try {
            $complete->handle($supplier, $actor, $validated['reason']);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['reason' => $exception->getMessage()]);
        }

        return back()->with('success', __('supplier.complete.done'));
    }
}
