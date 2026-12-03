<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Messages customers leave on a storefront's contact page, kept in Banij so
 * the shop reads and answers them here (storefront API `POST messages`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('website_contact_messages', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('website_id')->constrained('websites')->cascadeOnDelete();
            $table->string('name', 160);
            $table->string('email', 254);
            $table->string('phone', 32)->nullable();
            $table->string('subject', 200);
            $table->text('message');
            $table->timestamp('emailed_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->index(['website_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_contact_messages');
    }
};
