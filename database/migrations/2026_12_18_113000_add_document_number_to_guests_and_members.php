<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guests', function (Blueprint $table) {
            if (!Schema::hasColumn('guests', 'document_number')) {
                $table->string('document_number', 40)->nullable()->after('phone');
            }
        });

        Schema::table('guest_members', function (Blueprint $table) {
            if (!Schema::hasColumn('guest_members', 'document_number')) {
                $table->string('document_number', 40)->nullable()->after('name');
            }
        });
    }

    public function down(): void
    {
        Schema::table('guests', function (Blueprint $table) {
            if (Schema::hasColumn('guests', 'document_number')) {
                $table->dropColumn('document_number');
            }
        });

        Schema::table('guest_members', function (Blueprint $table) {
            if (Schema::hasColumn('guest_members', 'document_number')) {
                $table->dropColumn('document_number');
            }
        });
    }
};
