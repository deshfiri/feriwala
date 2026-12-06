<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Partner support tickets, phase 1.
 *
 * Departments are Banij's support teams; staff join them, and a category routes
 * a new ticket to one. A ticket belongs to one business account; its messages
 * are public (the partner sees them) or internal (staff only), and the split is
 * a column, never a UI choice. Status, assignment, priority and transfers are
 * recorded as events. Read state is per person, so one reader never marks a
 * ticket read for everyone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_departments', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('key', 64)->unique();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('support_department_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('support_department_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['support_department_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('support_categories', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('key', 64)->unique();
            $table->string('name', 120);
            $table->string('name_bn', 120)->nullable();
            $table->foreignId('support_department_id')->nullable()->constrained()->nullOnDelete();
            // What a partner may point at from this category: order, product, website, payment.
            $table->json('related_kinds')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('support_tickets', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('reference', 32)->unique();
            $table->foreignId('business_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('website_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('support_category_id')->constrained()->restrictOnDelete();
            $table->foreignId('support_department_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->string('subject', 200);
            $table->string('status', 32);
            $table->string('priority', 16)->default('normal');
            // A record the ticket is about, already checked to be the partner's own.
            $table->string('related_kind', 32)->nullable();
            $table->string('related_id', 64)->nullable();
            $table->string('related_label', 200)->nullable();
            $table->timestamp('last_activity_at');
            $table->timestamp('last_partner_message_at')->nullable();
            $table->timestamp('last_agent_message_at')->nullable();
            $table->timestamp('first_response_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->text('resolution_summary')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->unsignedSmallInteger('resolution_cycle')->default(1);
            $table->timestamps();

            $table->index(['business_account_id', 'status', 'last_activity_at']);
            $table->index(['support_department_id', 'status']);
            $table->index(['assigned_to', 'status']);
            $table->index('last_activity_at');
        });

        DB::statement("ALTER TABLE support_tickets ADD CONSTRAINT support_tickets_status_check CHECK (status IN ('open', 'in_progress', 'awaiting_reply', 'resolved', 'closed'))");
        DB::statement("ALTER TABLE support_tickets ADD CONSTRAINT support_tickets_priority_check CHECK (priority IN ('low', 'normal', 'high', 'urgent'))");

        Schema::create('support_ticket_messages', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('support_ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('author_id')->constrained('users')->restrictOnDelete();
            $table->string('author_type', 16);
            $table->string('visibility', 16);
            $table->text('body');
            $table->timestamps();

            $table->index(['support_ticket_id', 'visibility', 'id']);
        });

        DB::statement("ALTER TABLE support_ticket_messages ADD CONSTRAINT support_ticket_messages_author_check CHECK (author_type IN ('partner', 'staff'))");
        DB::statement("ALTER TABLE support_ticket_messages ADD CONSTRAINT support_ticket_messages_visibility_check CHECK (visibility IN ('public', 'internal'))");
        // A partner never writes an internal note.
        DB::statement("ALTER TABLE support_ticket_messages ADD CONSTRAINT support_ticket_messages_partner_public_check CHECK (author_type = 'staff' OR visibility = 'public')");

        Schema::create('support_ticket_attachments', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('support_ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('support_ticket_message_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stored_file_id')->constrained()->restrictOnDelete();
            $table->string('display_name', 200);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->timestamps();

            $table->index('support_ticket_message_id');
        });

        Schema::create('support_ticket_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('support_ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 32);
            $table->string('from_value', 120)->nullable();
            $table->string('to_value', 120)->nullable();
            $table->text('reason')->nullable();
            // Whether the partner may see this event in their history.
            $table->boolean('is_public')->default(false);
            $table->timestamp('created_at');

            $table->index(['support_ticket_id', 'id']);
        });

        Schema::create('support_ticket_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('support_ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('last_read_at');

            $table->unique(['support_ticket_id', 'user_id']);
        });

        Schema::create('support_ticket_feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('support_ticket_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('resolution_cycle');
            $table->foreignId('author_id')->constrained('users')->restrictOnDelete();
            $table->unsignedSmallInteger('rating');
            $table->text('comment')->nullable();
            $table->timestamps();

            $table->unique(['support_ticket_id', 'resolution_cycle'], 'support_ticket_feedback_cycle_unique');
        });

        DB::statement('ALTER TABLE support_ticket_feedback ADD CONSTRAINT support_ticket_feedback_rating_check CHECK (rating BETWEEN 1 AND 5)');

        $this->seedDefaults();
    }

    public function down(): void
    {
        Schema::dropIfExists('support_ticket_feedback');
        Schema::dropIfExists('support_ticket_reads');
        Schema::dropIfExists('support_ticket_events');
        Schema::dropIfExists('support_ticket_attachments');
        Schema::dropIfExists('support_ticket_messages');
        Schema::dropIfExists('support_tickets');
        Schema::dropIfExists('support_categories');
        Schema::dropIfExists('support_department_members');
        Schema::dropIfExists('support_departments');
    }

    /**
     * The departments and categories from the specification. Staff are added to
     * departments by an administrator; until then every ticket waits in the
     * unassigned queue, which is never a reason to refuse one.
     */
    protected function seedDefaults(): void
    {
        $now = Carbon::now();

        $departments = [
            'technical' => 'Technical',
            'operations' => 'Operations',
            'inventory' => 'Inventory',
            'accounts' => 'Accounts',
            'finance' => 'Finance',
            'partner_support' => 'Partner Support',
        ];

        $ids = [];

        foreach ($departments as $key => $name) {
            $ids[$key] = DB::table('support_departments')->insertGetId([
                'public_id' => (string) Str::ulid(),
                'key' => $key,
                'name' => $name,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $categories = [
            ['technical_support', 'Technical Support', 'কারিগরি সহায়তা', 'technical', ['website']],
            ['website_domain', 'Website & Domain', 'ওয়েবসাইট ও ডোমেইন', 'technical', ['website']],
            ['orders_delivery', 'Orders & Delivery', 'অর্ডার ও ডেলিভারি', 'operations', ['order', 'website']],
            ['products_inventory', 'Products & Inventory', 'পণ্য ও ইনভেন্টরি', 'inventory', ['product']],
            ['accounts_finance', 'Accounts & Finance', 'হিসাব ও আর্থিক', 'accounts', ['payment']],
            ['payment_gateway', 'Payment Gateway', 'পেমেন্ট গেটওয়ে', 'finance', ['payment', 'website']],
            ['sms_otp', 'SMS & OTP', 'এসএমএস ও ওটিপি', 'technical', ['website']],
            ['account_verification', 'Account & Verification', 'অ্যাকাউন্ট ও যাচাই', 'partner_support', []],
            ['general_support', 'General Support', 'সাধারণ সহায়তা', 'partner_support', []],
        ];

        foreach ($categories as $order => [$key, $name, $nameBn, $department, $kinds]) {
            DB::table('support_categories')->insert([
                'public_id' => (string) Str::ulid(),
                'key' => $key,
                'name' => $name,
                'name_bn' => $nameBn,
                'support_department_id' => $ids[$department],
                'related_kinds' => json_encode($kinds),
                'is_active' => true,
                'sort_order' => $order,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }
};
