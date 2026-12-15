<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Inventory\Actions\TransferPartnerStock;
use App\Domain\Inventory\Exceptions\InventoryRefused;
use App\Domain\Inventory\Models\PartnerStockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\Policies\InventoryPolicy;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Moving a Partner's stored units between Banij warehouses (step 6 of the My
 * Products plan).
 *
 * `inventory.edit`, asked before any rule runs, as for a central stock
 * adjustment: a move by hand is a change to where stock is.
 */
class PartnerStockTransferController extends Controller
{
    public function __construct(
        protected TransferPartnerStock $transfer,
    ) {}

    public function store(Request $request, string $item): RedirectResponse
    {
        $actor = $request->user();

        abort_if(! $actor instanceof User, 403);
        abort_unless(InventoryPolicy::canEdit($actor), 403);

        /** @var PartnerStockItem $record */
        $record = PartnerStockItem::query()->where('public_id', $item)->firstOrFail();

        $validated = $request->validate([
            'from' => ['required', 'string', Rule::exists(Warehouse::class, 'public_id')],
            'to' => ['required', 'string', 'different:from', Rule::exists(Warehouse::class, 'public_id')],
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'reason' => ['required', 'string', 'min:'.TransferPartnerStock::MINIMUM_REASON, 'max:1000'],
        ]);

        /** @var Warehouse $from */
        $from = Warehouse::query()->where('public_id', $validated['from'])->firstOrFail();
        /** @var Warehouse $to */
        $to = Warehouse::query()->where('public_id', $validated['to'])->firstOrFail();

        try {
            $this->transfer->handle($actor, $record, $from, $to, (int) $validated['quantity'], $validated['reason']);
        } catch (InventoryRefused $refused) {
            throw ValidationException::withMessages([
                ! $to->is_active ? 'to' : 'quantity' => $refused->getMessage(),
            ]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice('inventory.partner_stock.transfer.saved', (int) $validated['quantity'], [
            'count' => (int) $validated['quantity'],
            'from' => $from->name,
            'to' => $to->name,
        ])]);

        return back();
    }
}
