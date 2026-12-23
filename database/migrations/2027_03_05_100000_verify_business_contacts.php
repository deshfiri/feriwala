<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A business mobile or email of its own is proved before it counts (D113):
 * by a code sent to the mobile, and a link sent to the email. Null means not
 * proved, or the owner's own, which was proved at registration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_accounts', function (Blueprint $table) {
            $table->timestamp('business_mobile_verified_at')->nullable()->after('business_mobile');
            $table->timestamp('business_email_verified_at')->nullable()->after('business_email');
        });
    }

    public function down(): void
    {
        Schema::table('business_accounts', function (Blueprint $table) {
            $table->dropColumn(['business_mobile_verified_at', 'business_email_verified_at']);
        });
    }
};
