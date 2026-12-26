<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a package's card says (D136): a badge such as "Best value", the lines
 * written for it in English and Bangla, the package it builds on ("Everything
 * in Banij Pro, plus"), and its short line in Bangla.
 *
 * Words on a card only. Nothing here grants anything: what a package allows is
 * still its features, and what an account holds is still its own captured
 * terms.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->string('short_description_bn')->nullable()->after('short_description');
            $table->string('badge', 40)->nullable()->after('description');
            $table->string('badge_bn', 40)->nullable()->after('badge');
            $table->json('card_lines')->nullable()->after('badge_bn');
            $table->foreignId('builds_on_package_id')->nullable()->after('card_lines')
                ->constrained('packages')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('builds_on_package_id');
            $table->dropColumn(['short_description_bn', 'badge', 'badge_bn', 'card_lines']);
        });
    }
};
