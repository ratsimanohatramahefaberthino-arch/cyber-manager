<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Source unique et unifiée du statut MikroTik (barre supérieure, Portail Captif, Dashboard, Wi-Fi).
 * Durée de cache courte (8 s) pour éviter de ralentir les pages.
 */
class MikroTikStatusService
{
    private const CLE = 'mikrotik.statut';
    private const TTL = 8;

    public static function oublierCache(): void
    {
        try {
            Cache::forget(self::CLE);
        } catch (\Throwable) {
        }
    }

    /**
     * @return array{
     *   configure:bool, connecte:bool, verrouille:bool, verrou_valide:bool,
     *   conflit_serveur:bool, etat:string, libelle:string,
     *   identity:?string, version:?string, serial:?string, software_id:?string,
     *   model:?string, erreur:?string, verifie_a:string
     * }
     */
    public function obtenir(): array
    {
        $mt      = MikroTikService::depuisBase(['timeout' => 3.0]);
        $verrou  = MikroTikService::identiteVerrouillee();
        $conflit = MikroTikService::etatConflitServeur();

        if (!$mt->estConfigure()) {
            return [
                'configure'       => false,
                'connecte'        => false,
                'verrouille'      => false,
                'verrou_valide'   => false,
                'conflit_serveur' => false,
                'etat'            => 'non_configure',
                'libelle'         => 'Mode Réseau Local',
                'identity'        => null,
                'version'         => null,
                'serial'          => null,
                'software_id'     => null,
                'model'           => null,
                'erreur'          => null,
                'verifie_a'       => now()->toIso8601String(),
            ];
        }

        return Cache::remember(self::CLE, self::TTL, function () use ($mt, $verrou, $conflit) {
            try {
                $info        = $mt->testConnection();
                $verrouOk    = $verrou['actif'] && MikroTikService::identiteCorrespond($verrou, $info);
                $conflitActif = !empty($conflit['conflit']);

                if ($conflitActif) {
                    $etat    = 'conflit';
                    $libelle = 'Conflit multi-serveur';
                    $erreur  = "Piloté par un autre serveur ({$conflit['autre_tag']}). Cliquez pour prendre le contrôle.";
                } elseif (!$verrou['actif']) {
                    $etat    = 'non_verrouille';
                    $libelle = 'Routeur à verrouiller';
                    $erreur  = 'Identité matérielle non verrouillée : validez dans Portail Captif > Réseau.';
                } else {
                    $etat    = 'ok';
                    $libelle = 'MikroTik connecté';
                    $erreur  = null;
                }

                return [
                    'configure'       => true,
                    'connecte'        => true,
                    'verrouille'      => $verrou['actif'],
                    'verrou_valide'   => $verrouOk,
                    'conflit_serveur' => $conflitActif,
                    'etat'            => $etat,
                    'libelle'         => $libelle,
                    'identity'        => $info['identity']    ?? null,
                    'version'         => $info['version']     ?? null,
                    'serial'          => $info['serial']      ?? null,
                    'software_id'     => $info['software_id'] ?? null,
                    'model'           => $info['model']       ?? null,
                    'erreur'          => $erreur,
                    'verifie_a'       => now()->toIso8601String(),
                ];
            } catch (\Throwable $e) {
                $msg = mb_substr($e->getMessage(), 0, 220);

                return [
                    'configure'       => true,
                    'connecte'        => false,
                    'verrouille'      => $verrou['actif'],
                    'verrou_valide'   => false,
                    'conflit_serveur' => !empty($conflit['conflit']),
                    'etat'            => 'ko',
                    'libelle'         => 'Routeur injoignable',
                    'identity'        => $verrou['identity'],
                    'version'         => null,
                    'serial'          => $verrou['serial'],
                    'software_id'     => $verrou['software_id'],
                    'model'           => $verrou['model'],
                    'erreur'          => $msg,
                    'verifie_a'       => now()->toIso8601String(),
                ];
            }
        });
    }
}