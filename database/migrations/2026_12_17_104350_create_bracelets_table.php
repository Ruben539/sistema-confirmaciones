<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Access bracelets of an event (see App\Models\Bracelet). The printed QR holds a random code that is
 * stored only as a SHA-256 hash (to find it when scanned) and encrypted (to reprint the batch).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bracelets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            // Who wears it: the invitation, and inside it the holder, a named companion or an unnamed one
            $table->foreignId('guest_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('guest_member_id')->nullable()->constrained('guest_members')->nullOnDelete();
            $table->boolean('is_holder')->default(false);
            $table->string('person_name', 120)->nullable();
            $table->char('code_hash', 64)->unique();
            $table->text('code_encrypted');
            $table->string('last4', 4);
            $table->string('batch', 60)->nullable();
            $table->string('kind', 15)->default('blank'); // blank | personalized
            $table->string('status', 12)->default('available'); // available | assigned | revoked
            $table->timestamp('assigned_at')->nullable();
            $table->timestamp('checked_in_at')->nullable();
            $table->timestamp('last_scan_at')->nullable();
            $table->unsignedInteger('scan_count')->default(0);
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoked_reason', 120)->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['event_id', 'status']);
            $table->index(['event_id', 'batch']);
            $table->index('guest_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bracelets');
    }
};
