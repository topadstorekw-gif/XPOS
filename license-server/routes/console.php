<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('license:expire')->hourly();
