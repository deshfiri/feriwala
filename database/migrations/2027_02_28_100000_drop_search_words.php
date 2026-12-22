<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The Search Words list is gone (Project Owner, 2026-12-22: "Remove this
 * completely ... We don't need this"). The product search no longer reads
 * words that mean the same; spelling, Bangla in English letters, joined and
 * split words still find a product (D98, as amended by D104).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('search_word_groups');
    }

    /** Back as an empty table: the words themselves are not brought back. */
    public function down(): void
    {
        Schema::create('search_word_groups', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->jsonb('words');
            $table->timestamps();
        });
    }
};
