<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CyberSetting;
use App\Services\CarnetServeur;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

class DecouverteController extends Controller
{
    /**
     * Public : sert à reconnaître CE serveur (signature + identifiant) et à lui demander son carnet d'adresses.
     * Aucun secret : seulement ce qu'un poste du réseau pourrait trouver par un balayage.
     */
    public function show(): JsonResponse
    {
        $id = (string) CyberSetting::query()->where('cle', 'serveur_id')->value('valeur');
        if ($id === '') {
            // Secours si la migration n'a pas été lancée
            $id = (string) Str::uuid();
            CyberSetting::definir('serveur_id', $id);
        }

        $carnet = CarnetServeur::instantane((int) request()->getPort() ?: null);

        return response()->json([
            'cyber_manager'  => true,
            'serveur_id'     => $id,
            'nom_cyber'      => CyberSetting::tous()['nom_cyber'],
            'port'           => $carnet['port'],
            'adresses'       => $carnet['adresses'],
            'udp_port'       => $carnet['udp_port'],
            'ports_balayage' => $carnet['ports_balayage'],
        ]);
    }
}