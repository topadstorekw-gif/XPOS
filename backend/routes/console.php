<?php

use Illuminate\Support\Facades\Schedule;

// Refresh the license in the background so requests never wait for the license server
Schedule::command('xpos:license --refresh')->everyTenMinutes()->withoutOverlapping();

// Daily backup of the database + attachments (storage/app/backups, keeps the last 14)
Schedule::command('xpos:backup')->dailyAt('03:10')->withoutOverlapping();
