<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The language a notification to partners or vendors is sent in (D157): its
 * greeting, label and sign-off follow the one its writer chose. One already
 * written in Bangla is marked so; every other stays English, as it was sent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->string('locale', 5)->default('en')->after('kind');
        });

        DB::statement("UPDATE announcements SET locale = 'bn' WHERE concat_ws(' ', email_subject, email_body, sms_body) ~ '[ঀ-৿]'");
        DB::statement("ALTER TABLE announcements ADD CONSTRAINT announcements_locale_check CHECK (locale IN ('en', 'bn'))");
    }

    public function down(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->dropColumn('locale');
        });
    }
};
