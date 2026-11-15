<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * When a request reached HR (Head approved it, or it skipped the Head). HR's All Leave list
     * only shows requests that reached HR; ones the Head rejected, or the owner cancelled
     * before the Head decided, never did.
     */
    public function up(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->timestamp('sent_to_hr_at')->nullable()->after('head_approved_at');
        });

        // Existing data: anything HR had to deal with. (A cancelled request that skipped the
        // Head can't be told apart from one cancelled while waiting for the Head; it stays null.)
        DB::table('leave_requests')
            ->where(fn ($q) => $q
                ->whereIn('status', ['pending_hr', 'approved'])
                ->orWhereNotNull('head_approved_at')
                ->orWhereNotNull('hr_approved_at'))
            ->update(['sent_to_hr_at' => DB::raw('COALESCE(head_approved_at, hr_approved_at, created_at)')]);
    }

    public function down(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->dropColumn('sent_to_hr_at');
        });
    }
};
