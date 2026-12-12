<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Saved replies for support agents: a message written once and sent again with
 * a few keystrokes ("/" in the reply box, then its number or shortcut).
 *
 * One with no owner is the team's, shared with every agent and kept by whoever
 * runs support settings; one with an owner is that agent's own. A shortcut is
 * unique among the team's, and among each agent's own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_saved_replies', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('title', 120);
            $table->string('shortcut', 32);
            $table->text('body');
            $table->unsignedInteger('usage_count')->default(0);
            $table->timestamps();

            $table->index(['user_id', 'title']);
        });

        DB::statement('CREATE UNIQUE INDEX support_saved_replies_team_shortcut ON support_saved_replies (shortcut) WHERE user_id IS NULL');
        DB::statement('CREATE UNIQUE INDEX support_saved_replies_own_shortcut ON support_saved_replies (user_id, shortcut) WHERE user_id IS NOT NULL');
        DB::statement("ALTER TABLE support_saved_replies ADD CONSTRAINT support_saved_replies_shortcut_shape CHECK (shortcut ~ '^[a-z0-9][a-z0-9-]{0,31}$')");
    }

    public function down(): void
    {
        Schema::dropIfExists('support_saved_replies');
    }
};
