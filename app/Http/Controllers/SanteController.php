<?php

namespace App\Http\Controllers;

use App\Services\SanteService;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/sante — contrat attendu par CyberManager.Server.Host\HealthMonitor :
 *   ok, base, planificateur_s, horloge_bloquee  (+ domaine, lu par la télécommande).
 *
 * Route publique, locale, sans session ni cookie : le service l'interroge toutes les ~10 s.
 */
class SanteController extends Controller
{
    public function show(): JsonResponse
    {
        $base = SanteService::baseOk();

        return response()
            ->json([
                // « ok » = l'application répond ET sa base est saine (le HealthMonitor compte les échecs de base sur ok=false).
                'ok'              => $base,
                'base'            => $base,
                'planificateur_s' => SanteService::ageBattement(),
                // À brancher sur la détection d'horloge suspecte de la résilience (voir note de livraison).
                'horloge_bloquee' => false,
                'domaine'         => SanteService::domaine(),
            ])
            ->header('Cache-Control', 'no-store');
    }
}