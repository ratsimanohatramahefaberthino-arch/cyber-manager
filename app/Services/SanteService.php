<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Indicateurs de santé exposés par GET /api/sante et lus par le service Windows (HealthMonitor)
 * et par la télécommande.
 *
 * Aucune valeur en dur : le chemin du battement dérive de storage_path() (donc de APP_STORAGE_PATH,
 * c'est-à-dire de ProgramData en production).
 */
class SanteService
{
    // ------------------------------------------------------------------
    // Base de données
    // ------------------------------------------------------------------

    /** Vrai si la base répond ET contient le schéma de l'application (lecture réelle, pas un simple « select 1 »). */
    public static function baseOk(): bool
    {
        try {
            DB::select('select 1');
            DB::table('cyber_settings')->limit(1)->value('cle');

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    // ------------------------------------------------------------------
    // Battement du planificateur
    // ------------------------------------------------------------------

    public static function fichierBattement(): string
    {
        return storage_path('app' . DIRECTORY_SEPARATOR . 'cyber-manager' . DIRECTORY_SEPARATOR . 'planificateur.beat');
    }

    /** À appeler à chaque passage de `serveur:pulse` (une ligne dans handle()). Ne lève jamais d'exception. */
    public static function battement(): void
    {
        try {
            $fichier = self::fichierBattement();
            $dossier = dirname($fichier);
            if (!is_dir($dossier) && !@mkdir($dossier, 0775, true) && !is_dir($dossier)) {
                return;
            }
            @file_put_contents($fichier, (string) time(), LOCK_EX);
        } catch (\Throwable) {
            // un battement manqué n'est jamais une erreur fatale
        }
    }

    /** Secondes écoulées depuis le dernier battement, ou null s'il n'y en a jamais eu. */
    public static function ageBattement(): ?int
    {
        try {
            $fichier = self::fichierBattement();
            if (!is_file($fichier)) {
                return null;
            }
            $t = (int) trim((string) @file_get_contents($fichier));

            return $t > 0 ? max(0, time() - $t) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    // ------------------------------------------------------------------
    // Nom de domaine mémorisable du portail (affiché dans la télécommande)
    // ------------------------------------------------------------------

    /** Domaine réellement configuré dans l'interface, ou null. Jamais de valeur par défaut inventée. */
    public static function domaine(): ?string
    {
        try {
            $valeur = DB::table('cyber_settings')->where('cle', 'portail_domaine')->value('valeur');
            $valeur = is_string($valeur) ? strtolower(trim($valeur)) : '';

            return preg_match('/^[a-z0-9]([a-z0-9\-\.]*[a-z0-9])?$/', $valeur) === 1 ? $valeur : null;
        } catch (\Throwable) {
            return null;
        }
    }
}