<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Pouls du serveur : prioritaire, jamais ralenti par les tâches réseau (Règle 4)
Schedule::command('serveur:pulse')->everyTenSeconds();

// Synchronise les sessions Wi-Fi depuis le MikroTik en arrière-plan
Schedule::command('wifi:sync-sessions')
    ->everyFiveSeconds()
    ->withoutOverlapping(2)
    ->runInBackground();

// Expire les vouchers dépassés et réapprovisionne le pool de temporaires en arrière-plan
Schedule::command('vouchers:reapprovisionner')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground();

// Maintenance des postes : expiration des forfaits, gel des postes injoignables
Schedule::command('postes:maintenance')->everyTenSeconds();

// Accès Internet des postes : réconciliation réseau non bloquante
Schedule::command('postes:maintenance --reseau')
    ->everyThirtySeconds()
    ->withoutOverlapping(2)
    ->runInBackground();

// Réconciliation continue du portail captif et des adresses IP avec le routeur
Schedule::command('portail:reconcilier')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground();