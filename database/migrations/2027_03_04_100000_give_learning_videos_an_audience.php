<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Learning videos for partners, vendors or both (D112).
 *
 * Every video so far was for partners, and stays so. A vendor's progress, views
 * and notices are kept beside a person's, under their vendor login: each row is
 * one or the other, never both, never neither.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('learning_videos', function (Blueprint $table): void {
            $table->string('audience', 16)->default('partners');
            $table->index(['audience', 'status']);
        });

        DB::statement("ALTER TABLE learning_videos ADD CONSTRAINT learning_videos_audience_known CHECK (audience IN ('partners', 'vendors', 'everyone'))");

        foreach (['learning_video_progress', 'learning_video_views', 'learning_video_notifications'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->unsignedBigInteger('user_id')->nullable()->change();
                $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->cascadeOnDelete();
            });

            DB::statement("ALTER TABLE {$name} ADD CONSTRAINT {$name}_one_viewer CHECK ((user_id IS NULL) <> (supplier_id IS NULL))");
        }

        Schema::table('learning_video_progress', function (Blueprint $table): void {
            $table->unique(['learning_video_id', 'supplier_id']);
            $table->index(['supplier_id', 'last_watched_at']);
        });

        Schema::table('learning_video_views', function (Blueprint $table): void {
            $table->index(['supplier_id', 'learning_video_id', 'viewed_at']);
        });

        Schema::table('learning_video_notifications', function (Blueprint $table): void {
            $table->unique(['learning_video_id', 'supplier_id']);
        });
    }

    public function down(): void
    {
        foreach (['learning_video_progress', 'learning_video_views', 'learning_video_notifications'] as $name) {
            DB::table($name)->whereNotNull('supplier_id')->delete();
            DB::statement("ALTER TABLE {$name} DROP CONSTRAINT IF EXISTS {$name}_one_viewer");

            Schema::table($name, function (Blueprint $table) use ($name): void {
                if ($name !== 'learning_video_views') {
                    $table->dropUnique(['learning_video_id', 'supplier_id']);
                }

                $table->dropConstrainedForeignId('supplier_id');
                $table->unsignedBigInteger('user_id')->nullable(false)->change();
            });
        }

        DB::statement('ALTER TABLE learning_videos DROP CONSTRAINT IF EXISTS learning_videos_audience_known');

        Schema::table('learning_videos', function (Blueprint $table): void {
            $table->dropIndex(['audience', 'status']);
            $table->dropColumn('audience');
        });
    }
};
