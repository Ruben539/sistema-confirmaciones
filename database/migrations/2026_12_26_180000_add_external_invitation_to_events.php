<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The client already has a digital invitation made elsewhere: its link (one for the whole event) and the first
 * WhatsApp message (null = the usual one, see App\Services\ExternalInvitation).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->string('external_invitation_url', 300)->nullable();
            $table->text('external_invitation_text')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn(['external_invitation_url', 'external_invitation_text']);
        });
    }
};
