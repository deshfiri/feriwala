<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Staff-run Supplier onboarding: the full personal and business profile, the
 * initial password and the "change it on first sign-in" rule, a step between
 * KYC review and activation ("awaiting approval"), half-finished registrations
 * kept as drafts, document expiry on KYC verdicts, and one history of every
 * contact verification event (code sent, verified by code, verified by staff,
 * reset) for Suppliers and Banij users alike.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->char('country_code', 2)->default('BD')->after('locale');
            $table->string('business_type', 32)->nullable()->after('business_name');
            $table->string('business_registration_number')->nullable()->after('business_type');
            $table->text('business_description')->nullable()->after('business_registration_number');
            $table->string('business_phone', 20)->nullable()->after('business_address');
            $table->string('business_email')->nullable()->after('business_phone');
            $table->string('website_url', 500)->nullable()->after('business_email');
            $table->text('warehouse_address')->nullable()->after('website_url');

            $table->string('alternative_mobile', 20)->nullable()->after('mobile_verified_at');
            $table->string('identity_document_type', 16)->nullable()->after('contact_person_name');
            // Encrypted by the model: a national ID or passport number.
            $table->text('identity_document_number')->nullable()->after('identity_document_type');
            $table->text('personal_address')->nullable()->after('identity_document_number');

            $table->boolean('must_change_password')->default(false)->after('password');
            $table->timestamp('password_changed_at')->nullable()->after('must_change_password');
            $table->timestamp('kyc_verified_at')->nullable()->after('submitted_at');
            $table->foreignId('created_by')->nullable()->after('reviewed_by')->constrained('users')->nullOnDelete();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE suppliers DROP CONSTRAINT suppliers_status_known;
            ALTER TABLE suppliers
                ADD CONSTRAINT suppliers_status_known CHECK (
                    status IN (
                        'draft', 'verification_pending', 'kyc_pending', 'under_review',
                        'correction_required', 'awaiting_approval', 'approved', 'rejected',
                        'suspended', 'closed'
                    )
                ),
                ADD CONSTRAINT suppliers_alternative_mobile_is_e164 CHECK (
                    alternative_mobile IS NULL OR alternative_mobile ~ '^\+[1-9][0-9]{7,14}$'
                ),
                ADD CONSTRAINT suppliers_business_phone_is_e164 CHECK (
                    business_phone IS NULL OR business_phone ~ '^\+[1-9][0-9]{7,14}$'
                ),
                ADD CONSTRAINT suppliers_country_code_is_upper CHECK (country_code ~ '^[A-Z]{2}$'),
                ADD CONSTRAINT suppliers_identity_document_type_known CHECK (
                    identity_document_type IS NULL OR identity_document_type IN ('national_id', 'passport')
                );
        SQL);

        Schema::table('suppliers', function (Blueprint $table) {
            $table->index('business_type');
            $table->index('created_at');
        });

        // A KYC set can be limited to Suppliers of one business type, the way
        // it already can to a package or a country.
        Schema::table('kyc_batch_scopes', function (Blueprint $table) {
            $table->string('business_type', 32)->nullable()->after('country_code');
        });

        // A registration staff have started but not finished. Everything typed
        // so far is held encrypted (it can include an ID number); only the
        // names needed to find it again in the list sit in the clear.
        Schema::create('supplier_drafts', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('business_name')->nullable();
            $table->string('contact_person_name')->nullable();
            $table->text('data');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index('updated_at');
        });

        // Notes staff keep about a Supplier. Never shown to the Supplier.
        Schema::create('supplier_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
            $table->foreignId('author_id')->constrained('users')->restrictOnDelete();
            $table->text('body');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['supplier_id', 'id']);
        });

        // Written with the verdict (verdict rows are never edited afterwards).
        Schema::table('supplier_kyc_evidence_reviews', function (Blueprint $table) {
            $table->date('expires_on')->nullable()->after('note');
            $table->text('internal_note')->nullable()->after('expires_on');
            $table->index('expires_on');
        });

        // Which expiry reminders have gone out, so each is sent once.
        Schema::create('supplier_document_expiry_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_kyc_evidence_review_id')->constrained('supplier_kyc_evidence_reviews')->cascadeOnDelete();
            $table->string('kind', 16);
            $table->timestamp('sent_at')->useCurrent();

            $table->unique(['supplier_kyc_evidence_review_id', 'kind'], 'supplier_document_expiry_notice_once');
        });

        /*
         * Every contact verification event, in order: a code sent (by the
         * person or by staff), the channel verified by code, verified by staff
         * after another check, a verification reset, a contact changed. The
         * one place "how was this verified, by whom and when" is answered.
         */
        Schema::create('contact_verification_events', function (Blueprint $table) {
            $table->id();
            $table->string('identity_type', 16);
            $table->unsignedBigInteger('identity_id');
            $table->string('channel', 16);
            $table->string('event', 24);
            $table->string('method', 24)->nullable();
            // For a staff verification: how the person was checked instead.
            $table->string('check_method', 24)->nullable();
            $table->string('contact_hint', 64)->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('reason')->nullable();
            $table->text('remarks')->nullable();
            $table->string('evidence_disk', 32)->nullable();
            $table->string('evidence_path')->nullable();
            $table->string('evidence_name')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['identity_type', 'identity_id', 'channel', 'id'], 'contact_verification_events_lookup');
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE contact_verification_events
                ADD CONSTRAINT contact_verification_events_identity_known CHECK (identity_type IN ('user', 'supplier')),
                ADD CONSTRAINT contact_verification_events_channel_known CHECK (channel IN ('email', 'mobile')),
                ADD CONSTRAINT contact_verification_events_event_known CHECK (
                    event IN ('code_sent', 'verified', 'manually_verified', 'reset', 'contact_changed', 'failed')
                ),
                ADD CONSTRAINT contact_verification_events_method_known CHECK (
                    method IS NULL OR method IN ('mobile_otp', 'email_otp', 'email_link', 'manual')
                ),
                ADD CONSTRAINT contact_verification_events_check_method_known CHECK (
                    check_method IS NULL OR check_method IN ('phone_call', 'video_call', 'in_person', 'document_check', 'other')
                );

            CREATE OR REPLACE FUNCTION feriwala_contact_verification_events_append_only() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'contact verification events are append-only: % is not permitted', TG_OP
                    USING ERRCODE = 'restrict_violation';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER contact_verification_events_append_only
                BEFORE UPDATE ON contact_verification_events
                FOR EACH ROW EXECUTE FUNCTION feriwala_contact_verification_events_append_only();
        SQL);

        // A channel can be reset and confirmed by staff again, so one staff
        // confirmation per channel ever is no longer the rule; the newest is
        // the one that counts.
        Schema::table('staff_contact_verifications', function (Blueprint $table) {
            $table->dropUnique(['identity_type', 'identity_id', 'channel']);
            $table->index(['identity_type', 'identity_id', 'channel', 'id'], 'staff_contact_verifications_lookup');
        });
    }

    public function down(): void
    {
        Schema::table('staff_contact_verifications', function (Blueprint $table) {
            $table->dropIndex('staff_contact_verifications_lookup');
            $table->unique(['identity_type', 'identity_id', 'channel']);
        });

        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS contact_verification_events_append_only ON contact_verification_events;
            DROP FUNCTION IF EXISTS feriwala_contact_verification_events_append_only();
        SQL);
        Schema::dropIfExists('contact_verification_events');

        Schema::dropIfExists('supplier_document_expiry_notices');

        Schema::table('supplier_kyc_evidence_reviews', function (Blueprint $table) {
            $table->dropIndex(['expires_on']);
            $table->dropColumn(['expires_on', 'internal_note']);
        });

        Schema::dropIfExists('supplier_notes');
        Schema::dropIfExists('supplier_drafts');

        Schema::table('kyc_batch_scopes', function (Blueprint $table) {
            $table->dropColumn('business_type');
        });

        DB::unprepared(<<<'SQL'
            UPDATE suppliers SET status = 'under_review' WHERE status = 'awaiting_approval';
            ALTER TABLE suppliers
                DROP CONSTRAINT suppliers_status_known,
                DROP CONSTRAINT suppliers_alternative_mobile_is_e164,
                DROP CONSTRAINT suppliers_business_phone_is_e164,
                DROP CONSTRAINT suppliers_country_code_is_upper,
                DROP CONSTRAINT suppliers_identity_document_type_known;
            ALTER TABLE suppliers
                ADD CONSTRAINT suppliers_status_known CHECK (
                    status IN (
                        'draft', 'verification_pending', 'kyc_pending', 'under_review',
                        'correction_required', 'approved', 'rejected', 'suspended', 'closed'
                    )
                );
        SQL);

        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropIndex(['business_type']);
            $table->dropIndex(['created_at']);
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn([
                'country_code', 'business_type', 'business_registration_number', 'business_description',
                'business_phone', 'business_email', 'website_url', 'warehouse_address', 'alternative_mobile',
                'identity_document_type', 'identity_document_number', 'personal_address',
                'must_change_password', 'password_changed_at', 'kyc_verified_at',
            ]);
        });
    }
};
