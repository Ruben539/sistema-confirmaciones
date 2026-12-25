<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Internal channel of each event between the door (hostesses) and the planner. Separate from
 * guest_messages: nothing here goes out by WhatsApp.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_team_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            // null = written by the system, or by a user that was deleted
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->string('kind', 16)->default('text'); // text | alert | system
            $table->string('tag', 32)->nullable();       // see EventTeamMessage::TAGS
            $table->timestamp('created_at')->useCurrent();

            $table->index(['event_id', 'id']);
        });

        // Last message each person saw in each event's channel
        Schema::create('event_team_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('last_read_message_id')->default(0);
            $table->timestamp('updated_at')->nullable();

            $table->unique(['event_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_team_reads');
        Schema::dropIfExists('event_team_messages');
    }
};
