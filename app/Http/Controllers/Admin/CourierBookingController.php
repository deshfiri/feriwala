<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Courier\Actions\BookWithDefaultCourier;
use App\Domain\Courier\Enums\CourierBookingStatus;
use App\Domain\Courier\Exceptions\CourierBookingRefused;
use App\Domain\Courier\Exceptions\CourierProviderUnavailable;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Order\Models\Order;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * "Book courier" on a Store Order: the parcel goes to the default courier
 * chosen under Settings → Couriers.
 */
class CourierBookingController extends Controller
{
    public function store(
        Request $request,
        string $order,
        BookWithDefaultCourier $book,
    ): RedirectResponse {
        $actor = $request->user();
        abort_if(! $actor instanceof User, 403);

        Gate::forUser($actor)->authorize('manageShipments', Shipment::class);

        /** @var Order $record */
        $record = Order::query()->where('public_id', $order)->firstOrFail();
        try {
            $attempt = $book->handle($record, $actor);
        } catch (CourierBookingRefused|CourierProviderUnavailable $exception) {
            throw ValidationException::withMessages(['courier' => $exception->getMessage()]);
        }

        Inertia::flash('toast', match ($attempt->status) {
            CourierBookingStatus::Booked => ['type' => 'success', 'message' => __('courier.booking.flash.booked')],
            CourierBookingStatus::Uncertain => ['type' => 'warning', 'message' => __('courier.booking.flash.uncertain')],
            CourierBookingStatus::Failed => ['type' => 'error', 'message' => __('courier.booking.flash.failed', ['reason' => (string) $attempt->failure_message])],
            CourierBookingStatus::Pending => ['type' => 'info', 'message' => __('courier.booking.flash.pending')],
        });

        return back();
    }
}
