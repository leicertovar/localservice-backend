<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Enviar recordatorios de citas diariamente a las 8 AM
Schedule::command('citas:recordatorios')->dailyAt('08:00');

// Preparar las citas que se repiten, tres días antes
Schedule::command('citas:recurrentes')->dailyAt('07:00');
