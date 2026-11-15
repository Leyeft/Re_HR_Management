<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| When a request (or a cancellation) the Head never answered was passed to HR, on the last
| working day before the leave starts. Empty = not escalated.
*/
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->timestamp('escalated_at')->nullable()->after('cancel_rejection_reason');
        });
    }

    public function down(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->dropColumn('escalated_at');
        });
    }
};
