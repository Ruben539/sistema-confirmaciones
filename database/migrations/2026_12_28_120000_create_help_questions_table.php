<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Questions the help chat could not answer, for the admin to complete resources/help/guia.md. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('help_questions', function (Blueprint $table) {
            $table->id();
            $table->string('role', 20);
            $table->string('screen', 40)->nullable();
            $table->string('question', 500);
            $table->unsignedInteger('times')->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('help_questions');
    }
};
