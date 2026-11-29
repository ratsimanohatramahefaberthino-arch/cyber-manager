<?php

namespace App\Console\Commands;

use App\Services\PortailSynchroniseur;
use Illuminate\Console\Command;

/**
 * Remet le routeur en accord avec les adresses ACTUELLES du serveur (walled garden, DNS, page de connexion).
 * Planifiée chaque minute ; ne touche au routeur que si quelque chose a changé.
 */
class PortailReconcilier extends Command
{
    protected $signature = 'portail:reconcilier {--force : Réapplique la configuration même si rien n\'a changé}';

    protected $description = 'Synchronise le routeur MikroTik avec les adresses actuelles du serveur';

    public function handle(): int
    {
        $r = (new PortailSynchroniseur())->reconcilier((bool) $this->option('force'));

        $this->line('[' . $r['action'] . '] ' . $r['message']);

        return $r['ok'] ? self::SUCCESS : self::FAILURE;
    }
}