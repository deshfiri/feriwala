<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An exchange's price difference is settled like a sale (D35, amended
 * 2027-01-16, Project Owner). The original sale stands; on the difference
 * Banij first takes its charges — its extra wholesale cost, any delivery the
 * customer paid, the 1% COD charge on the cash the courier collected, a
 * gateway fee the Partner covers, any COD shortfall — and the rest is the
 * Partner's: credited 24 hours after the replacement is delivered and kept,
 * or charged to their wallet (owed when it cannot cover it) when negative.
 *
 *   - exchange_collected_by: who took the customer's money — the courier,
 *     Banij's gateway, or the shop itself (then Banij never had it, and the
 *     Partner is charged Banij's part instead);
 *   - exchange_partner_share, _status, _reason, _breakdown: the share, where it
 *     stands (held, waiting for review, held back, credited, charged, owed …),
 *     why, and the whole calculation frozen with it;
 *   - exchange_share_release_at, _posted_at, _wallet_transaction_id: the end of
 *     the hold, and the posting.
 *
 * A negative share is a case charge of its own kind, so it is owed and
 * collected exactly as every other Partner charge is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_returns', function (Blueprint $table) {
            $table->string('exchange_collected_by', 16)->nullable();
            $table->decimal('exchange_partner_share', 19, 2)->nullable();
            $table->string('exchange_share_status', 16)->nullable();
            $table->string('exchange_share_reason', 48)->nullable();
            $table->jsonb('exchange_share_breakdown')->nullable();
            $table->timestamp('exchange_share_release_at')->nullable();
            $table->timestamp('exchange_share_posted_at')->nullable();
            $table->foreignId('exchange_share_wallet_transaction_id')->nullable()->constrained('wallet_transactions')->nullOnDelete();

            $table->index(['exchange_share_status', 'exchange_share_release_at']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE order_returns
                ADD CONSTRAINT order_returns_exchange_collected_by_known CHECK (
                    exchange_collected_by IS NULL OR exchange_collected_by IN ('courier', 'gateway', 'shop')
                ),
                ADD CONSTRAINT order_returns_exchange_share_status_known CHECK (
                    exchange_share_status IS NULL OR exchange_share_status IN (
                        'holding', 'review', 'blocked', 'failed', 'none', 'credited', 'charged', 'owed'
                    )
                ),
                -- Posted exactly when it was credited, charged or recorded as owed.
                ADD CONSTRAINT order_returns_exchange_share_posted_matches_status CHECK (
                    (exchange_share_posted_at IS NOT NULL)
                        = COALESCE(exchange_share_status IN ('credited', 'charged', 'owed'), false)
                ),
                -- A credit is a wallet transaction: one without it never happened.
                ADD CONSTRAINT order_returns_exchange_share_credit_has_transaction CHECK (
                    exchange_share_status IS DISTINCT FROM 'credited' OR exchange_share_wallet_transaction_id IS NOT NULL
                ),
                -- Held, worked out as nothing, or posted: always with its figure.
                ADD CONSTRAINT order_returns_exchange_share_has_figure CHECK (
                    exchange_share_status IS NULL
                    OR exchange_share_status IN ('review', 'blocked', 'failed')
                    OR exchange_partner_share IS NOT NULL
                )
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE order_return_charges
                DROP CONSTRAINT IF EXISTS order_return_charges_kind_known,
                ADD CONSTRAINT order_return_charges_kind_known CHECK (
                    kind IN ('return_charge', 'exchange_delivery', 'damage_loss', 'damage_delivery', 'exchange_share')
                )
        SQL);
    }

    public function down(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE order_return_charges
                DROP CONSTRAINT IF EXISTS order_return_charges_kind_known,
                ADD CONSTRAINT order_return_charges_kind_known CHECK (
                    kind IN ('return_charge', 'exchange_delivery', 'damage_loss', 'damage_delivery')
                )
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE order_returns
                DROP CONSTRAINT IF EXISTS order_returns_exchange_share_has_figure,
                DROP CONSTRAINT IF EXISTS order_returns_exchange_share_credit_has_transaction,
                DROP CONSTRAINT IF EXISTS order_returns_exchange_share_posted_matches_status,
                DROP CONSTRAINT IF EXISTS order_returns_exchange_share_status_known,
                DROP CONSTRAINT IF EXISTS order_returns_exchange_collected_by_known
        SQL);

        Schema::table('order_returns', function (Blueprint $table) {
            $table->dropIndex(['exchange_share_status', 'exchange_share_release_at']);
            $table->dropConstrainedForeignId('exchange_share_wallet_transaction_id');
            $table->dropColumn([
                'exchange_collected_by', 'exchange_partner_share', 'exchange_share_status', 'exchange_share_reason',
                'exchange_share_breakdown', 'exchange_share_release_at', 'exchange_share_posted_at',
            ]);
        });
    }
};
