<?php

namespace App\Services;

use App\Models\Poste;
use App\Models\Session;
use App\Models\Voucher;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Agrège les indicateurs essentiels du cybercafé pour le Dashboard.
 * Ne bloque jamais l'affichage de la page sur une connexion MikroTik lente :
 * s'appuie sur les caches courts et le statut unifié (Règle 4).
 */
class DashboardService
{
    public function __construct(
        private MikroTikStatusService $mikroTikStatus,
        private WifiSessionService $wifiSessions,
    ) {
    }

    public function getStats(): array
    {
        return [
            'recette'  => $this->getRecetteJour(),
            'postes'   => $this->getPosteStats(),
            'wifi'     => $this->getWifiStats(),
            'vouchers' => $this->getVoucherStats(),
            'recentes' => $this->getDernieresSessions(),
            'mikrotik' => $this->getMikroTikStatus(),
        ];
    }

    private function getRecetteJour(): array
    {
        $debutJour = Carbon::today();

        $sessionsJour = Session::query()
            ->where('date_heure_debut', '>=', $debutJour)
            ->whereIn('etat', ['terminee', 'en_cours', 'en_pause'])
            ->get();

        $totalPostes = (int) $sessionsJour->where('type_session', 'ethernet')->sum('montant_total');
        $totalWifi   = (int) $sessionsJour->where('type_session', 'wifi')->sum('montant_total');

        return [
            'total'       => $totalPostes + $totalWifi,
            'postes'      => $totalPostes,
            'wifi'        => $totalWifi,
            'nb_sessions' => $sessionsJour->count(),
        ];
    }

    private function getPosteStats(): array
    {
        $delai = Poste::delaiHorsLigne();

        $total = Poste::count();
        $occupes = Poste::where('actif', true)
            ->whereIn('etat', ['occupe', 'en_utilisation'])
            ->count();
        $disponibles = Poste::where('actif', true)
            ->where('etat', 'disponible')
            ->count();
        $suspendus = Poste::where('actif', true)
            ->where('etat', 'suspendu')
            ->count();
        $horsLigne = Poste::where('actif', true)
            ->where(function ($q) use ($delai) {
                $q->whereNull('dernier_heartbeat')
                  ->orWhere('dernier_heartbeat', '<', now()->subSeconds($delai));
            })
            ->count();

        $taux = $total > 0 ? round(($occupes / $total) * 100) : 0;

        return [
            'total'       => $total,
            'occupes'     => $occupes,
            'disponibles' => $disponibles,
            'suspendus'   => $suspendus,
            'hors_ligne'  => $horsLigne,
            'taux'        => $taux,
        ];
    }

    private function getWifiStats(): array
    {
        $sessionsEnCours = Session::where('type_session', 'wifi')
            ->whereIn('etat', ['en_cours', 'en_pause'])
            ->count();

        $macs = $this->wifiSessions->macsEncoreActives();
        $actifsRouteur = is_array($macs) ? count($macs) : $sessionsEnCours;

        return [
            'clients_actifs' => max($sessionsEnCours, $actifsRouteur),
        ];
    }

    private function getVoucherStats(): array
    {
        return [
            'disponibles' => Voucher::where('etat', 'disponible')->count(),
            'total'       => Voucher::count(),
        ];
    }

    private function getDernieresSessions(): array
    {
        return Session::with(['poste'])
            ->orderByDesc('id')
            ->limit(5)
            ->get()
            ->map(function ($s) {
                $nom = $s->type_session === 'ethernet'
                    ? ($s->poste?->nom_poste ?? 'Poste PC')
                    : ($s->client_mac ? 'Wi-Fi (' . substr($s->client_mac, -5) . ')' : 'Client Wi-Fi');

                return [
                    'id'            => $s->id,
                    'nom'           => $nom,
                    'type'          => $s->type_session,
                    'etat'          => $s->etat,
                    'montant'       => (int) ($s->montant_total ?? 0),
                    'duree_min'     => max(1, (int) round($s->secondesConsommees() / 60)),
                    'date_formatee' => $s->date_heure_debut?->locale('fr')->diffForHumans() ?? '—',
                ];
            })
            ->toArray();
    }

    private function getMikroTikStatus(): array
    {
        $s = $this->mikroTikStatus->obtenir();

        return [
            'connecte' => (bool) ($s['connecte'] ?? false),
            'identity' => $s['identity'] ?? null,
            'version'  => $s['version'] ?? '',
            'board'    => $s['model'] ?? '',
            'erreur'   => $s['erreur'] ?? null,
        ];
    }
}