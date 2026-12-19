<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // The WhatsApp bot confirmed youth/child-only invitations as 1 adult + the invitation (e.g. 1 youth
    // confirmed as 2 people). A confirmation can never be for more people than invited: set it to the invitation.
    public function up(): void
    {
        DB::table('guests')
            ->whereColumn('confirmed_passes', '>', 'passes')
            ->update([
                'confirmed_adults' => DB::raw('adults'),
                'confirmed_youth' => DB::raw('youth'),
                'confirmed_children' => DB::raw('children'),
                'confirmed_passes' => DB::raw('passes'),
            ]);
    }

    public function down(): void
    {
        // Data fix: nothing to undo
    }
};
