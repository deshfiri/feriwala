<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A change one Super Admin asks to make to another Super Admin's login, held
 * until the person it is about approves it. Nothing about the login changes
 * while a row here is pending, rejected, withdrawn or expired.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_change_requests', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();

            $table->foreignId('requester_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('subject_id')->constrained('users')->cascadeOnDelete();

            $table->string('change', 16);
            // The full role set asked for, when the change is to roles.
            $table->jsonb('roles')->nullable();
            $table->text('reason');

            $table->string('status', 16)->default('pending');
            $table->timestamp('expires_at');
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();

            $table->timestamps();

            $table->index(['subject_id', 'status']);
        });

        DB::statement("ALTER TABLE staff_change_requests ADD CONSTRAINT staff_change_requests_status_known CHECK (status IN ('pending', 'approved', 'rejected', 'withdrawn', 'expired'))");
        DB::statement("ALTER TABLE staff_change_requests ADD CONSTRAINT staff_change_requests_change_known CHECK (change IN ('suspend', 'deactivate', 'change_roles'))");
        DB::statement('ALTER TABLE staff_change_requests ADD CONSTRAINT staff_change_requests_not_self CHECK (requester_id <> subject_id)');
        DB::statement("ALTER TABLE staff_change_requests ADD CONSTRAINT staff_change_requests_roles_for_roles CHECK ((change = 'change_roles') = (roles IS NOT NULL))");

        // One open request per login and kind of change: asking twice is the same ask.
        DB::statement("CREATE UNIQUE INDEX staff_change_requests_one_pending ON staff_change_requests (subject_id, change) WHERE status = 'pending'");
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_change_requests');
    }
};
