<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A registration waiting for its email address to be verified (D152). It is not
 * an account: nobody can sign in with it, and it becomes one only when the link
 * or the code in the email is used. What is never verified is deleted.
 *
 * The address is deliberately not unique. Somebody typing another person's
 * address must not be able to stop, or take over, that person's own sign-up:
 * each registration has its own link and code, and the first one verified wins.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pending_registrations', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();

            $table->string('name');
            $table->string('email')->index();
            $table->string('mobile', 20);
            $table->string('password');
            $table->string('country', 2);
            $table->date('date_of_birth')->nullable();
            $table->string('gender', 20)->nullable();
            $table->string('nationality', 64)->nullable();
            $table->string('locale', 5);
            $table->string('referral_code', 16)->nullable();
            $table->string('invitation', 64)->nullable();

            $table->timestamp('expires_at')->index();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pending_registrations');
    }
};
