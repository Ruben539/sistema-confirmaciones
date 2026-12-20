<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * With more than one Baileys bot running (one per WhatsApp number), the bot each guest talks to
 * (its BOT_SESSION), so what is sent to them from the panel goes out from that same number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guests', function (Blueprint $table) {
            $table->string('whatsapp_session', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('guests', function (Blueprint $table) {
            $table->dropColumn('whatsapp_session');
        });
    }
};
