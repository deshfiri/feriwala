<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A Vendor's passkeys (D69), shaped like `passkeys` and kept apart from it as
 * the accounts are (D25): a passkey found here can only sign in a Vendor, and
 * one found there can only sign in a Partner or staff.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_passkeys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->index()->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('credential_id')->unique();
            $table->json('credential');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_passkeys');
    }
};
