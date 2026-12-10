<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Technical errors, kept by the reference the person was shown, so support
 * can find what happened from what they read out (Admin → Error reports).
 * Kept 90 days (App\Domain\Audit\Models\ErrorReport::prunable).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('error_reports', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 16)->unique();
            $table->unsignedSmallInteger('status');
            $table->string('exception', 255);
            $table->text('message')->nullable();
            $table->string('location', 255)->nullable();
            $table->text('trace')->nullable();
            $table->string('method', 8)->nullable();
            $table->string('url', 2000)->nullable();
            $table->string('route', 191)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('error_reports');
    }
};
