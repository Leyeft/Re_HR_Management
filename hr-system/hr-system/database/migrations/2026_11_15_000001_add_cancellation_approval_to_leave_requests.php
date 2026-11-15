<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * Cancelling leave that someone already approved needs approval too (the Head, or HR
     * for a Head's own leave / a department with no Head). The request keeps its status
     * until the decision; cancellation_reason (already there) holds the employee's reason.
     */
    public function up(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->timestamp('cancel_requested_at')->nullable()->after('cancellation_reason');
            $table->foreignId('cancel_decided_by')->nullable()->after('cancel_requested_at')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('cancel_decided_at')->nullable()->after('cancel_decided_by');
            $table->string('cancel_rejection_reason')->nullable()->after('cancel_decided_at');
        });
    }

    public function down(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cancel_decided_by');
            $table->dropColumn(['cancel_requested_at', 'cancel_decided_at', 'cancel_rejection_reason']);
        });
    }
};
