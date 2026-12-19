<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Chats now show up as soon as the invitation goes out: guests who only got messages from the system
    // (invitation, reminder, QR) before this change get the time of their last message.
    public function up(): void
    {
        DB::table('guests')
            ->whereNull('last_message_at')
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('guest_messages')->whereColumn('guest_messages.guest_id', 'guests.id'))
            ->update([
                'last_message_at' => DB::raw('(SELECT MAX(gm.created_at) FROM guest_messages gm WHERE gm.guest_id = guests.id)'),
            ]);
    }

    public function down(): void
    {
        // Data fix: nothing to undo
    }
};
