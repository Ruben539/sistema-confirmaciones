<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How the event uses bracelets: 'none' (only the WhatsApp QR pass) or 'access' (entry and attendance).
 * Kept as a string so a consumption mode can be added later without another column.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('events', 'bracelet_mode')) {
            Schema::table('events', function (Blueprint $table) {
                $table->string('bracelet_mode', 20)->default('none');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('events', 'bracelet_mode')) {
            Schema::table('events', function (Blueprint $table) {
                $table->dropColumn('bracelet_mode');
            });
        }
    }
};
