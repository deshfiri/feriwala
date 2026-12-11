<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * A parcel coming back from the courier (return to origin, closing the gap D56
 * names): a dispatched order that was not delivered, or not in full, is
 * expected back. It waits in Returns until staff receive it and say, line by
 * line, how many units go back into stock and how many are damaged.
 *
 * No money is recorded here. Delivery and return charges belong to the
 * delivery outcome (D55) and refunds to the undelivered-order refund (D56).
 *
 * Orders already undelivered when this runs are opened as waiting, so they
 * show up in Returns straight away.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('courier_returns', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('reference', 48)->unique();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->foreignId('business_account_id')->constrained('business_accounts')->restrictOnDelete();
            $table->foreignId('website_id')->nullable()->constrained('websites')->nullOnDelete();
            // The delivery status that opened it: failed_delivery, return_requested, returned, cancelled, partially_delivered, refunded.
            $table->string('reason', 32);
            $table->string('status', 24)->default('waiting_for_parcel');
            $table->timestamp('opened_at');
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('received_at')->nullable();
            $table->text('received_note')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 32)->nullable();
            $table->timestamps();

            $table->index(['status', 'opened_at']);
        });

        Schema::create('courier_return_items', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('courier_return_id')->constrained('courier_returns')->restrictOnDelete();
            $table->foreignId('order_item_id')->constrained('order_items')->restrictOnDelete();
            // How many units of the line went out with the parcel.
            $table->unsignedInteger('quantity_sent');
            $table->unsignedInteger('restocked_quantity')->default(0);
            $table->unsignedInteger('damaged_quantity')->default(0);
            $table->timestamps();

            $table->unique(['courier_return_id', 'order_item_id']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE courier_returns
                ADD CONSTRAINT courier_returns_status_known CHECK (
                    status IN ('waiting_for_parcel', 'received', 'cancelled')
                ),
                ADD CONSTRAINT courier_returns_reason_known CHECK (
                    reason IN ('failed_delivery', 'return_requested', 'returned', 'cancelled', 'partially_delivered', 'refunded')
                ),
                ADD CONSTRAINT courier_returns_received_has_receiver CHECK (
                    status <> 'received' OR received_at IS NOT NULL
                ),
                ADD CONSTRAINT courier_returns_cancelled_has_reason CHECK (
                    status <> 'cancelled' OR (cancelled_at IS NOT NULL AND cancel_reason IN ('sent_again', 'delivered'))
                );

            -- One parcel expected back per order at a time.
            CREATE UNIQUE INDEX courier_returns_one_waiting_per_order
                ON courier_returns (order_id) WHERE status = 'waiting_for_parcel';

            ALTER TABLE courier_return_items
                ADD CONSTRAINT courier_return_items_sent_positive CHECK (quantity_sent > 0),
                ADD CONSTRAINT courier_return_items_within_sent CHECK (
                    restocked_quantity + damaged_quantity <= quantity_sent
                );
        SQL);

        $this->openForOrdersAlreadyUndelivered();
    }

    public function down(): void
    {
        Schema::dropIfExists('courier_return_items');
        Schema::dropIfExists('courier_returns');
    }

    /**
     * Orders that were dispatched and are now undelivered: failed, coming back,
     * returned, cancelled at the courier, partly delivered, or refunded after a
     * failed delivery.
     */
    protected function openForOrdersAlreadyUndelivered(): void
    {
        $now = now();

        $orders = DB::table('orders as o')
            ->where(fn ($q) => $q
                ->whereIn('o.delivery_status', ['failed_delivery', 'return_requested', 'returned', 'cancelled', 'partially_delivered'])
                ->orWhere(fn ($refunded) => $refunded
                    ->where('o.delivery_status', 'refunded')
                    ->whereExists(fn ($history) => $history->selectRaw('1')
                        ->from('order_delivery_status_history as h')
                        ->whereColumn('h.order_id', 'o.id')
                        ->whereIn('h.new_status', ['failed_delivery', 'return_requested', 'returned']))))
            // Delivered once: goods coming back are a customer's return case (D35).
            ->whereNotExists(fn ($history) => $history->selectRaw('1')
                ->from('order_delivery_status_history as h')
                ->whereColumn('h.order_id', 'o.id')
                ->where('h.new_status', 'delivered'))
            ->whereExists(fn ($q) => $q->selectRaw('1')
                ->from('shipments as s')
                ->whereColumn('s.order_id', 'o.id'))
            ->whereExists(fn ($q) => $q->selectRaw('1')
                ->from('order_items as i')
                ->join('stock_reservations as r', 'r.id', '=', 'i.stock_reservation_id')
                ->whereColumn('i.order_id', 'o.id')
                ->where('r.status', 'committed'))
            ->orderBy('o.id')
            ->get(['o.id', 'o.reference', 'o.business_account_id', 'o.website_id', 'o.delivery_status']);

        foreach ($orders as $order) {
            $returnId = DB::table('courier_returns')->insertGetId([
                'public_id' => (string) Str::ulid(),
                'reference' => 'RTO-'.$order->reference,
                'order_id' => $order->id,
                'business_account_id' => $order->business_account_id,
                'website_id' => $order->website_id,
                'reason' => $order->delivery_status,
                'status' => 'waiting_for_parcel',
                'opened_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $lines = DB::table('order_items as i')
                ->join('stock_reservations as r', 'r.id', '=', 'i.stock_reservation_id')
                ->where('i.order_id', $order->id)
                ->where('r.status', 'committed')
                ->where('i.quantity', '>', 0)
                ->orderBy('i.id')
                ->get(['i.id', 'i.quantity']);

            foreach ($lines as $line) {
                DB::table('courier_return_items')->insert([
                    'public_id' => (string) Str::ulid(),
                    'courier_return_id' => $returnId,
                    'order_item_id' => $line->id,
                    'quantity_sent' => $line->quantity,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }
};
