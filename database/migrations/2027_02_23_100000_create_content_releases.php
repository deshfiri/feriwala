<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The Content Library by product (D92): a product has releases, a release has
 * items, and an item is one file, one text or one link.
 *
 * Added beside `content_library_items` and `product_contents`, which are not
 * changed: what they hold is copied here by the migration after this one.
 *
 * A serial belongs to its product and type for good. It is unique together with
 * them, deleted items included, and handed out from `content_sequences`, so a
 * number is never given twice and never given again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_releases', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('source', 20)->default('upload');
            // The row this release was copied from, and the title staff once typed.
            $table->unsignedBigInteger('legacy_id')->nullable();
            $table->text('legacy_title')->nullable();
            $table->string('status', 16);
            $table->text('notes')->nullable();
            $table->text('internal_notes')->nullable();
            $table->boolean('notify_partners')->default(true);
            // One press of Publish is one release, however often it is sent.
            $table->uuid('request_key')->nullable()->unique();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['product_id', 'published_at']);
            $table->index(['status', 'scheduled_at']);
            $table->unique(['source', 'legacy_id', 'product_id']);
        });

        Schema::create('content_items', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('content_release_id')->constrained('content_releases')->cascadeOnDelete();
            $table->string('type', 32);
            $table->unsignedInteger('serial')->nullable();
            $table->string('status', 16);
            $table->foreignId('stored_file_id')->nullable()->constrained('stored_files')->restrictOnDelete();
            $table->foreignId('thumbnail_file_id')->nullable()->constrained('stored_files')->nullOnDelete();
            $table->string('original_name', 255)->nullable();
            $table->text('body')->nullable();
            $table->text('url')->nullable();
            $table->text('label')->nullable();
            $table->text('description')->nullable();
            $table->text('alt')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            // Why staff should look at an item copied from before (poster or picture?).
            $table->string('review_reason', 30)->nullable();
            $table->unsignedInteger('downloads_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['product_id', 'type', 'serial']);
            $table->index(['content_release_id', 'sort_order']);
            $table->index('stored_file_id');
            $table->index('thumbnail_file_id');
        });

        Schema::create('content_sequences', function (Blueprint $table) {
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('type', 32);
            $table->unsignedInteger('last_serial');
            $table->primary(['product_id', 'type']);
        });

        Schema::create('content_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('content_item_id')->constrained('content_items')->cascadeOnDelete();
            $table->foreignId('business_account_id')->nullable()->constrained('business_accounts')->nullOnDelete();
            $table->timestamp('viewed_at');
            $table->unique(['user_id', 'content_item_id']);
            $table->index('content_item_id');
        });

        // "Mark all as read" is one moment, not a row for every item.
        Schema::create('content_readers', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->timestamp('all_read_at');
        });

        Schema::create('content_downloads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('content_item_id')->constrained('content_items')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('business_account_id')->nullable()->constrained('business_accounts')->nullOnDelete();
            $table->string('kind', 10);
            $table->timestamp('downloaded_at');
            $table->index(['content_item_id', 'downloaded_at']);
        });

        Schema::create('content_archives', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            // The very files asked for: the same request finds the same ZIP.
            $table->char('fingerprint', 64);
            $table->string('name', 255);
            $table->jsonb('item_ids');
            $table->jsonb('skipped')->default('[]');
            $table->string('status', 16);
            $table->string('failure', 30)->nullable();
            $table->unsignedInteger('files_total')->default(0);
            $table->unsignedInteger('files_done')->default(0);
            $table->unsignedBigInteger('bytes_total')->default(0);
            $table->unsignedBigInteger('bytes_done')->default(0);
            $table->foreignId('stored_file_id')->nullable()->constrained('stored_files')->nullOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index('expires_at');
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE content_releases
                ADD CONSTRAINT content_releases_status_known CHECK (status IN ('draft', 'scheduled', 'published', 'unpublished')),
                ADD CONSTRAINT content_releases_source_known CHECK (source IN ('upload', 'library', 'product_update')),
                ADD CONSTRAINT content_releases_scheduled_has_time CHECK (status <> 'scheduled' OR scheduled_at IS NOT NULL),
                ADD CONSTRAINT content_releases_published_has_time CHECK (status <> 'published' OR published_at IS NOT NULL);

            ALTER TABLE content_items
                ADD CONSTRAINT content_items_status_known CHECK (status IN ('draft', 'scheduled', 'published', 'unpublished')),
                ADD CONSTRAINT content_items_is_one_thing CHECK (num_nonnulls(stored_file_id, body, url) = 1),
                ADD CONSTRAINT content_items_published_is_numbered CHECK (status <> 'published' OR (serial IS NOT NULL AND published_at IS NOT NULL)),
                ADD CONSTRAINT content_items_serial_positive CHECK (serial IS NULL OR serial > 0);

            ALTER TABLE content_archives
                ADD CONSTRAINT content_archives_status_known CHECK (status IN ('pending', 'preparing', 'ready', 'failed'));

            -- What a Partner's list counts and sorts by, read from the index alone.
            CREATE INDEX content_items_live ON content_items (product_id, published_at DESC, type, content_release_id)
                WHERE status = 'published' AND deleted_at IS NULL;

            -- One live ZIP for one set of files, however many ask at once.
            CREATE UNIQUE INDEX content_archives_one_live ON content_archives (fingerprint)
                WHERE status IN ('pending', 'preparing', 'ready');
        SQL);
    }

    public function down(): void
    {
        foreach (['content_archives', 'content_downloads', 'content_readers', 'content_views', 'content_sequences', 'content_items', 'content_releases'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
