<?php

use App\Domain\ContentLibrary\Actions\ImportEarlierContent;
use Illuminate\Database\Migrations\Migration;

/**
 * Copies what the Content Library already held into releases and items (D92), so
 * the redesigned library opens with everything in it.
 *
 * Only adds rows: the earlier tables, their files and their dates stay as they
 * are, nobody is notified and nothing is marked new. Safe to run again
 * (`php artisan content-library import`), and undone by dropping what it filled.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(ImportEarlierContent::class)->handle();
    }

    public function down(): void
    {
        app(ImportEarlierContent::class)->undo();
    }
};
