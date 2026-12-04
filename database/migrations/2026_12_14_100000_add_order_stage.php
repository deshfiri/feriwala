<?php

use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Models\Order;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One stage per order that everybody sees (D50), and the courier and delivery
 * moves it needs that the maps did not have yet: out for delivery on the
 * courier's own track, and a partial delivery on both.
 *
 * Additive: no status is removed or renamed, and no order's own status,
 * fulfilment, delivery or courier track is rewritten. Every existing order's
 * stage is worked out from those tracks once, here.
 */
return new class extends Migration
{
    /** @var array<string, array{label: string, terminal: bool}> */
    private const COURIER_STATUSES = [
        'out_for_delivery' => ['label' => 'Out for delivery', 'terminal' => false],
        'partially_delivered' => ['label' => 'Partially delivered', 'terminal' => true],
    ];

    /** @var array<string, list<string>> */
    private const COURIER_MOVES = [
        'in_transit' => ['out_for_delivery', 'partially_delivered'],
        'out_for_delivery' => ['delivered', 'partially_delivered', 'failed_delivery'],
    ];

    /** @var array<string, list<string>> */
    private const DELIVERY_MOVES = [
        'in_transit' => ['partially_delivered'],
        'out_for_delivery' => ['partially_delivered'],
        'partially_delivered' => ['return_requested'],
    ];

    public function up(): void
    {
        $now = now();

        $courierOrder = (int) DB::table('order_courier_statuses')->max('sort_order');

        foreach (self::COURIER_STATUSES as $code => $row) {
            DB::table('order_courier_statuses')->insertOrIgnore([
                'code' => $code,
                'label' => $row['label'],
                'is_system' => true,
                'is_terminal' => $row['terminal'],
                'sort_order' => ++$courierOrder,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        DB::table('order_delivery_statuses')->insertOrIgnore([
            'code' => 'partially_delivered',
            'label' => 'Partially delivered',
            'is_system' => true,
            'is_terminal' => false,
            'sort_order' => (int) DB::table('order_delivery_statuses')->max('sort_order') + 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->moves('order_courier_status_transitions', self::COURIER_MOVES, $now);
        $this->moves('order_delivery_status_transitions', self::DELIVERY_MOVES, $now);

        Schema::table('orders', function (Blueprint $table) {
            $table->string('stage', 32)->default(OrderStage::Pending->value);
            $table->index(['stage', 'placed_at']);
        });

        $values = implode(', ', array_map(fn (OrderStage $stage) => "'{$stage->value}'", OrderStage::cases()));
        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_stage_known CHECK (stage IN ({$values}))");

        // Every existing order's stage, worked out once from its own tracks and cases.
        Order::query()->orderBy('id')->chunkById(500, function ($orders): void {
            foreach ($orders as $order) {
                $order->refreshStage();
            }
        });
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_stage_known');

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['stage', 'placed_at']);
            $table->dropColumn('stage');
        });

        // System statuses and moves are fixed by trigger and are never removed.
    }

    /**
     * @param  array<string, list<string>>  $moves
     */
    private function moves(string $table, array $moves, mixed $now): void
    {
        foreach ($moves as $from => $targets) {
            foreach ($targets as $to) {
                DB::table($table)->insertOrIgnore([
                    'from_status' => $from,
                    'to_status' => $to,
                    'is_system' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }
};
