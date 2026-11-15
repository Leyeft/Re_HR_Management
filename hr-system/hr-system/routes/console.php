<?php

/*
| Custom Artisan commands (php artisan <name>).
|
| leave:escalate — pass to HR the leave requests and cancellations a Head hasn't answered by
| the last working day before the leave. The app already runs this once a day by itself (the
| EscalateOverdueLeave middleware); the command is for running it by hand or from a scheduler.
*/

use App\Services\LeaveEscalation;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('leave:escalate', function (LeaveEscalation $escalation) {
    $count = $escalation->run();
    $this->info("{$count} overdue leave request(s) passed to HR.");
})->purpose('Pass leave the Head has not answered by the day before it starts to HR');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
