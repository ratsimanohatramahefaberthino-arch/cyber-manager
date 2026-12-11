<?php

namespace App\Console\Commands;

use App\Services\PortailSynchroniseur;
use Illuminate\Console\Command;

/**
 * Remet le routeur en accord avec l'adresse ACTUELLE du serveur (walled garden, DNS, page de connexion).
 * Planifiée chaque minute ; ne retourne un code d'échec que si --strict est demandé (évite les traces
 * bruyantes en boucle dans laravel.log lors d'une coupure passagère du routeur).
 */
class PortailReconcilier extends Command
{
    protected $signature = 'portail:reconcilier
                            {--force : Réapplique la configuration et revendique la propriété du routeur}
                            {--strict : Retourne FAILURE en cas d\'échec (diagnostic manuel)}';

    protected $description = 'Synchronise le routeur MikroTik avec les adresses actuelles du serveur';

    public function handle(): int
    {
        $r = (new PortailSynchroniseur())->reconcilier((bool) $this->option('force'));

        $this->line('[' . $r['action'] . '] ' . $r['message']);

        if ($this->option('strict')) {
            return $r['ok'] ? self::SUCCESS : self::FAILURE;
        }

        return self::SUCCESS;
    }
}