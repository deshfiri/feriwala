<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The Learning Center (decided 2026-12-14, Project Owner): learning videos
 * Banij publishes for every Partner, in categories staff manage, with each
 * person's watch progress and the playback actually started — not page loads —
 * as views.
 *
 *   - learning_categories: dynamic, ordered, can be turned off; seeded with the
 *     owner's thirteen starting categories, in English and Bangla.
 *   - learning_videos: played from a link, never a file uploaded to Banij
 *     (decided 2026-12-15: "there will be no server uploaded video option") —
 *     YouTube, Vimeo, Bunny Stream or Cloudflare Stream in their own player,
 *     or a Cloudflare R2 or other MP4/HLS link in the browser's. A link into
 *     Banij's own R2 bucket stays private and plays through short-lived
 *     signed links. Draft, scheduled, published, unpublished or archived;
 *     soft-deleted.
 *   - learning_video_progress: one row per person and video, kept across
 *     devices: where they stopped, how long they watched, which stretches of
 *     the video they played (so each second counts once), and when they
 *     finished.
 *   - learning_video_views: one row per playback started.
 *   - learning_video_notifications: who was told of a video, so a retried
 *     delivery tells nobody twice.
 */
return new class extends Migration
{
    /** @var list<array{0: string, 1: string}> */
    protected const CATEGORIES = [
        ['Getting Started', 'শুরু করা'],
        ['Banij Software Tutorials', 'বণিজ সফটওয়্যার টিউটোরিয়াল'],
        ['Product Management', 'পণ্য ব্যবস্থাপনা'],
        ['My Products', 'আমার পণ্য'],
        ['Order Management', 'অর্ডার ব্যবস্থাপনা'],
        ['Inventory Management', 'ইনভেন্টরি ব্যবস্থাপনা'],
        ['Website Management', 'ওয়েবসাইট ব্যবস্থাপনা'],
        ['Payments & Wallet', 'পেমেন্ট ও ওয়ালেট'],
        ['Fulfillment & Delivery', 'ফুলফিলমেন্ট ও ডেলিভারি'],
        ['Facebook Marketing', 'ফেসবুক মার্কেটিং'],
        ['Business Guidelines', 'ব্যবসায়িক নির্দেশিকা'],
        ['New Features & Updates', 'নতুন ফিচার ও আপডেট'],
        ['Frequently Asked Questions', 'সচরাচর জিজ্ঞাসা'],
    ];

    public function up(): void
    {
        Schema::create('learning_categories', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('name', 120);
            $table->string('name_bn', 120)->nullable();
            $table->string('slug', 140)->unique();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_enabled')->default(true);
            $table->timestamps();

            $table->index(['is_enabled', 'sort_order']);
        });

        Schema::create('learning_videos', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('learning_category_id')->constrained('learning_categories')->restrictOnDelete();
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->string('source', 20);
            // The link staff gave, made canonical (a Cloudflare Stream id becomes its embed link).
            $table->string('url', 2048);
            // A player provider's own id for the video, worked out from the link: YouTube's,
            // Vimeo's, Bunny Stream's "library/video", Cloudflare Stream's. None for a file link.
            $table->string('provider_id', 100)->nullable();
            // For a private Cloudflare R2 link: the object's key in Banij's own bucket.
            $table->string('storage_key', 1024)->nullable();
            // A provider's own thumbnail, and an image staff uploaded in its place.
            $table->string('thumbnail_url', 2048)->nullable();
            $table->foreignId('thumbnail_file_id')->nullable()->constrained('stored_files')->nullOnDelete();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->jsonb('keywords')->default('[]');
            $table->integer('priority')->default(0);
            $table->timestampTz('published_at')->nullable();
            $table->boolean('is_featured')->default(false);
            $table->boolean('show_on_dashboard')->default(true);
            $table->boolean('notify_partners')->default(false);
            $table->timestampTz('notified_at')->nullable();
            $table->string('status', 16)->default('draft');
            $table->unsignedBigInteger('views_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'published_at']);
            $table->index(['learning_category_id', 'status']);
        });

        Schema::create('learning_video_progress', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('learning_video_id')->constrained('learning_videos')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('business_account_id')->nullable()->constrained('business_accounts')->nullOnDelete();
            $table->unsignedInteger('position_seconds')->default(0);
            $table->unsignedInteger('watched_seconds')->default(0);
            // The stretches of the video played, joined: [[from, to], …] in seconds.
            $table->jsonb('watched_ranges')->default('[]');
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->unsignedSmallInteger('percent')->default(0);
            $table->timestampTz('started_at');
            $table->timestampTz('last_watched_at');
            $table->timestampTz('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['learning_video_id', 'user_id']);
            $table->index(['user_id', 'last_watched_at']);
            $table->index('business_account_id');
        });

        Schema::create('learning_video_views', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('learning_video_id')->constrained('learning_videos')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('business_account_id')->nullable()->constrained('business_accounts')->nullOnDelete();
            $table->timestampTz('viewed_at');

            $table->index(['learning_video_id', 'viewed_at']);
            $table->index(['user_id', 'learning_video_id', 'viewed_at']);
        });

        Schema::create('learning_video_notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('learning_video_id')->constrained('learning_videos')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestampTz('created_at');

            $table->unique(['learning_video_id', 'user_id']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE learning_videos
                ADD CONSTRAINT learning_videos_status_known CHECK (
                    status IN ('draft', 'scheduled', 'published', 'unpublished', 'archived')
                ),
                ADD CONSTRAINT learning_videos_source_known CHECK (
                    source IN ('youtube', 'vimeo', 'bunny', 'cloudflare_stream', 'r2', 'url')
                ),
                ADD CONSTRAINT learning_videos_player_has_id CHECK (
                    (source IN ('youtube', 'vimeo', 'bunny', 'cloudflare_stream')) = (provider_id IS NOT NULL)
                ),
                ADD CONSTRAINT learning_videos_private_only_r2 CHECK (
                    storage_key IS NULL OR source = 'r2'
                ),
                ADD CONSTRAINT learning_videos_live_has_date CHECK (
                    status NOT IN ('scheduled', 'published') OR published_at IS NOT NULL
                );

            ALTER TABLE learning_video_progress
                ADD CONSTRAINT learning_video_progress_percent CHECK (percent BETWEEN 0 AND 100);
        SQL);

        $now = now();

        foreach (self::CATEGORIES as $order => [$name, $nameBn]) {
            DB::table('learning_categories')->insert([
                'public_id' => (string) Str::ulid(),
                'name' => $name,
                'name_bn' => $nameBn,
                'slug' => Str::slug($name),
                'sort_order' => $order + 1,
                'is_enabled' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('learning_video_notifications');
        Schema::dropIfExists('learning_video_views');
        Schema::dropIfExists('learning_video_progress');
        Schema::dropIfExists('learning_videos');
        Schema::dropIfExists('learning_categories');
    }
};
