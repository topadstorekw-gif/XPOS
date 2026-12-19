<?php

use Illuminate\Support\Facades\Schedule;

// Refresh the license in the background so requests never wait for the license server
Schedule::command('xpos:license --refresh')->everyTenMinutes()->withoutOverlapping();
