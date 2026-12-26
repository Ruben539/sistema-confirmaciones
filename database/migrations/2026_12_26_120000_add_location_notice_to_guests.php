<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Last corrected location each guest was told about by WhatsApp, and when: the same correction goes out once,
 * and changing the location again allows a new notice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guests', function (Blueprint $table) {
            $table->string('location_notice', 255)->nullable();
            $table->timestamp('location_notice_sent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('guests', function (Blueprint $table) {
            $table->dropColumn(['location_notice', 'location_notice_sent_at']);
        });
    }
};
