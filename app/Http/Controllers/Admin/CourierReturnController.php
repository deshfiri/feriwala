<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Order\Actions\ReceiveCourierReturn;
use App\Domain\Order\Enums\ChargeParty;
use App\Domain\Order\Enums\CourierReturnStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Models\CourierReturn;
use App\Domain\Order\Models\CourierReturnItem;
use App\Http\Controllers\Concerns\RunsCaseActions;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A parcel coming back from the courier undelivered, in Returns: what went
 * out, and the one step it waits for — receiving it into stock or damaged
 * stock ({@see ReceiveCourierReturn}).
 */
class CourierReturnController extends Controller
{
    use RunsCaseActions;

    public function __construct(
        protected ReceiveCourierReturn $receive,
    ) {}

    public function show(Request $request, string $courierReturn): Response
    {
        $viewer = $this->actor($request);

        abort_unless($viewer->can(PermissionCatalogue::name(PermissionModule::ReturnCase, PermissionAction::View)), 403);

        $record = $this->find($courierReturn);
        $record->load(['order', 'businessAccount', 'website', 'receiver', 'items.orderItem.stockReservation']);

        return Inertia::render('admin/cases/courier-return', [
            'courier_return' => [
                'id' => $record->public_id,
                'reference' => $record->reference,
                'status' => $record->status->value,
                'status_label' => $record->status->label(),
                'status_tone' => $record->status->tone(),
                'reason' => $record->reason,
                'reason_label' => OrderDeliveryStatus::tryFrom($record->reason)?->label() ?? $record->reason,
                'opened_at' => $record->opened_at->toIso8601String(),
                'received_at' => $record->received_at?->toIso8601String(),
                'received_by' => $record->receiver?->name,
                'received_note' => $record->received_note,
                'cancelled_at' => $record->cancelled_at?->toIso8601String(),
                'cancel_reason' => $record->cancel_reason,
                'order' => [
                    'reference' => $record->order->reference,
                    'url' => route('admin.orders.show', $record->order->public_id),
                ],
                'partner' => $record->businessAccount->name,
                'store' => $record->website?->name,
                'lines' => $record->items->map(fn (CourierReturnItem $item) => [
                    'id' => $item->public_id,
                    'product' => $item->orderItem->product_name,
                    'variant' => $item->orderItem->variant_label,
                    'sku' => $item->orderItem->sku,
                    'source' => match (true) {
                        $item->orderItem->stockReservation?->isPartnerSourced() === true => 'partner',
                        $item->orderItem->stockReservation?->isSupplierSourced() === true => 'vendor',
                        default => 'warehouse',
                    },
                    'quantity_sent' => $item->quantity_sent,
                    'restocked' => $item->restocked_quantity,
                    'damaged' => $item->damaged_quantity,
                    'damage_responsibility' => $item->damage_responsibility,
                ])->values()->all(),
            ],
            'can' => [
                'receive' => $record->status === CourierReturnStatus::WaitingForParcel
                    && $viewer->can(PermissionCatalogue::name(PermissionModule::ReturnCase, PermissionAction::Receive)),
            ],
        ]);
    }

    public function receive(Request $request, string $courierReturn): RedirectResponse
    {
        $actor = $this->actor($request);
        $record = $this->find($courierReturn);

        $validated = $request->validate([
            'lines' => ['required', 'array', 'max:200'],
            'lines.*.id' => ['required', 'string', 'max:40'],
            'lines.*.restock' => ['required', 'integer', 'min:0', 'max:100000'],
            'lines.*.damaged' => ['required', 'integer', 'min:0', 'max:100000'],
            'note' => ['nullable', 'string', 'max:1000'],
            'damage_responsibility' => ['nullable', 'string', 'in:partner,banij'],
        ]);

        $counts = [];

        foreach ($validated['lines'] as $line) {
            $counts[(string) $line['id']] = ['restock' => (int) $line['restock'], 'damaged' => (int) $line['damaged']];
        }

        return $this->attempt(
            fn () => $this->receive->handle(
                $actor,
                $record,
                $counts,
                $validated['note'] ?? null,
                isset($validated['damage_responsibility']) ? ChargeParty::from($validated['damage_responsibility']) : null,
            ),
            'cases.flash.courier_return_received',
        );
    }

    protected function find(string $publicId): CourierReturn
    {
        /** @var CourierReturn $record */
        $record = CourierReturn::query()->where('public_id', $publicId)->firstOrFail();

        return $record;
    }
}
