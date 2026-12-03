<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Updates of the partner storefronts, sent from Banij (D49).
 *
 * `store_releases` is one signed version; `store_installations` what each store
 * said it runs; `store_rollouts` one version being sent out; `store_updates` how
 * it went at each store. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_releases', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('version', 20)->unique();
            $table->unsignedBigInteger('version_order')->index();
            $table->string('notes', 2000)->nullable();
            $table->string('commit', 64)->nullable();
            // The exact bytes the signature is over; never rewritten.
            $table->text('manifest');
            $table->string('signature', 200);
            $table->unsignedBigInteger('size');
            $table->unsignedInteger('pieces');
            $table->string('status', 12)->default('receiving');
            $table->timestamp('ready_at')->nullable();
            $table->timestamps();
        });

        Schema::create('store_installations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('website_id')->unique()->constrained('websites')->cascadeOnDelete();
            $table->string('version', 20);
            $table->string('php', 20)->nullable();
            $table->timestamp('seen_at');
            $table->timestamps();

            $table->index('version');
        });

        Schema::create('store_rollouts', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('store_release_id')->constrained('store_releases')->restrictOnDelete();
            $table->foreignId('test_website_id')->nullable()->constrained('websites')->nullOnDelete();
            $table->string('status', 12);
            $table->unsignedSmallInteger('current_group')->default(0);
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('stopped_because', 40)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('store_updates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_rollout_id')->constrained('store_rollouts')->cascadeOnDelete();
            $table->foreignId('website_id')->constrained('websites')->cascadeOnDelete();
            $table->unsignedSmallInteger('group_number');
            $table->string('wants', 10)->default('install');
            $table->string('status', 12)->default('waiting');
            $table->unsignedSmallInteger('attempt')->default(1);
            $table->unsignedSmallInteger('asks')->default(0);
            $table->string('step', 20)->nullable();
            $table->string('reason', 40)->nullable();
            $table->string('detail', 300)->nullable();
            $table->string('from_version', 20)->nullable();
            $table->timestamp('asked_at')->nullable();
            $table->timestamp('heard_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['store_rollout_id', 'website_id']);
            $table->index(['store_rollout_id', 'status', 'group_number']);
            $table->index(['website_id', 'status']);
        });

        // Only one version is sent out at a time.
        DB::statement("CREATE UNIQUE INDEX store_rollouts_one_open ON store_rollouts ((true)) WHERE status IN ('testing', 'running', 'paused', 'stopped', 'going_back')");
    }

    public function down(): void
    {
        Schema::dropIfExists('store_updates');
        Schema::dropIfExists('store_rollouts');
        Schema::dropIfExists('store_installations');
        Schema::dropIfExists('store_releases');
    }
};
