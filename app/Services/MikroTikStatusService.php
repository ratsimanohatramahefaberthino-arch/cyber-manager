<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Statut de connexion MikroTik pour la barre supérieure.
 * Durée de cache courte (8 s) pour une réactivité immédiate sans ralentir les requêtes.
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
     *   identity:?string, version:?string, serial:?string, software_id:?string,
     *   model:?string, erreur:?string, verifie_a:string
     * }
     */
    public function obtenir(): array
    {
        $mt     = MikroTikService::depuisBase(['timeout' => 3.0]);
        $verrou = MikroTikService::identiteVerrouillee();

        if (!$mt->estConfigure()) {
            return [
                'configure'     => false,
                'connecte'      => false,
                'verrouille'    => false,
                'verrou_valide' => false,
                'identity'      => null,
                'version'       => null,
                'serial'        => null,
                'software_id'   => null,
                'model'         => null,
                'erreur'        => null,
                'verifie_a'     => now()->toIso8601String(),
            ];
        }

        return Cache::remember(self::CLE, self::TTL, function () use ($mt, $verrou) {
            try {
                $info = $mt->testConnection();

                return [
                    'configure'     => true,
                    'connecte'      => true,
                    'verrouille'    => $verrou['actif'],
                    'verrou_valide' => $verrou['actif'] && MikroTikService::identiteCorrespond($verrou, $info),
                    'identity'      => $info['identity']    ?? null,
                    'version'       => $info['version']     ?? null,
                    'serial'        => $info['serial']      ?? null,
                    'software_id'   => $info['software_id'] ?? null,
                    'model'         => $info['model']       ?? null,
                    'erreur'        => null,
                    'verifie_a'     => now()->toIso8601String(),
                ];
            } catch (\Throwable $e) {
                return [
                    'configure'     => true,
                    'connecte'      => false,
                    'verrouille'    => $verrou['actif'],
                    'verrou_valide' => false,
                    'identity'      => $verrou['identity'],
                    'version'       => null,
                    'serial'        => $verrou['serial'],
                    'software_id'   => $verrou['software_id'],
                    'model'         => $verrou['model'],
                    'erreur'        => mb_substr($e->getMessage(), 0, 220),
                    'verifie_a'     => now()->toIso8601String(),
                ];
            }
        });
    }
}