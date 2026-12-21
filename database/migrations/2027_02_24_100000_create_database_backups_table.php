<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Every copy of the database sent to the backup bucket, and every try that failed (D97). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('database_backups', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('status', 16)->index();
            // Null for the nightly one.
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('object_key')->nullable()->unique();
            $table->unsignedBigInteger('bytes')->nullable();
            $table->string('sha256', 64)->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable()->index();
            // When it was deleted from the bucket, having been kept long enough.
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('database_backups');
    }
};
