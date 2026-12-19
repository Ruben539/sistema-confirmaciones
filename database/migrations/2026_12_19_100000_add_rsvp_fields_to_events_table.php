<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Extra data asked to the guest when confirming on the web page: { document: bool, companions: bool }
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            if (!Schema::hasColumn('events', 'rsvp_fields')) {
                $table->json('rsvp_fields')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            if (Schema::hasColumn('events', 'rsvp_fields')) {
                $table->dropColumn('rsvp_fields');
            }
        });
    }
};
