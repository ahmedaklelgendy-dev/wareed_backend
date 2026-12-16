<?php

use Illuminate\Support\Facades\Schedule;

$minutes = (int) config('wareed.followup_interval_minutes', 30);

if ($minutes > 0) {
    Schedule::command('wareed:followups')->everyThirtyMinutes()->withoutOverlapping();
}
