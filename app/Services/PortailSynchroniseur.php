<?php

namespace App\Services;

use App\Models\CyberSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Réconciliation du routeur : calcule l'état désiré (adresses, port réel, nom de domaine),
 * l'applique au MikroTik et pousse automatiquement tous les vouchers en attente (Règles 2 & 4).
 */
final class PortailSynchroniseur
{
    private const VALIDITE_SECONDES = 900;
    private const PAUSE_APRES_ECHEC_SECONDES = 60;

    private MikroTikService $mt;

    public function __construct(?MikroTikService $mt = null)
    {
        $this->mt = $mt ?? new MikroTikService();
    }

    public function etatDesire(): array
    {
        $port   = CarnetServeur::portHttp();
        $forcee = (string) CyberSetting::reseau('portail_ip_serveur');

        $face = null;
        if ($forcee !== '' && ReseauService::valide($forcee)) {
            $face = $forcee;
        } else {
            try {
                $face = $this->mt->detecterIpLocaleVersRouteur();
            } catch (\Throwable) {
            }
        }

        $ips   = CarnetServeur::adresses($face);
        $bases = CarnetServeur::urls($port, $face);

        return [
            'port'    => $port,
            'face'    => $face,
            'ips'     => $ips,
            'bases'   => $bases,
            'domaine' => $this->domaine(),
            'url'     => ($bases[0] ?? '') . '/portail',
        ];
    }

    public function reconcilier(bool $force = false): array
    {
        if (!$this->mt->estConfigure()) {
            return $this->resultat('ignore', true, 'Aucun routeur configuré.');
        }

        if (!$force && $this->enPauseApresEchec()) {
            return $this->resultat('attente', true, 'Nouvel essai dans quelques instants.');
        }

        $e = $this->etatDesire();

        if ($e['bases'] === []) {
            return $this->noter(false, null, 'Aucune adresse réseau utilisable.');
        }

        $hash = sha1(json_encode([$e['bases'], $e['domaine'], $e['face']]));

        if (!$force
            && CyberSetting::reseau('portail_etat_hash') === $hash
            && CyberSetting::reseau('portail_sync_ok') === '1'
            && $this->etatRecent()) {
            return $this->resultat('aucune', true, 'Routeur déjà à jour.');
        }

        try {
            $this->mt->enSession(function (MikroTikService $mt) use ($e) {
                $mt->synchroniserWalledGarden($e['ips'], (string) $e['port']);
                $mt->verifierEtAjusterDhcpDns();
                $mt->configurerDnsLocal($e['domaine'], $e['face'] ?? $e['ips'][0]);

                if (!$mt->installerRedirectionHotspot($e['url'], $e['bases'])) {
                    throw new RuntimeException('Le fichier de redirection n\'a pas pu être écrit sur le routeur.');
                }

                $mt->viderCacheDns();
            });

            // Règle 4 : Dès que le routeur répond, pousser tous les vouchers créés en attente
            try {
                app(VoucherService::class)->synchroniserVouchersEnAttente(100);
            } catch (\Throwable $eSync) {
                Log::warning('Rattrapage vouchers MikroTik : ' . $eSync->getMessage());
            }

        } catch (\Throwable $ex) {
            Log::warning('Portail : réconciliation échouée', ['error' => $ex->getMessage()]);
            return $this->noter(false, null, $this->messageRouteur($ex));
        }

        CyberSetting::setReseau('portail_etat_hash', $hash);
        CyberSetting::setReseau('portail_etat_at', now()->toIso8601String());

        $message = 'Routeur synchronisé : ' . count($e['bases']) . ' adresse(s) déclarée(s). Les vouchers en attente sont synchronisés.';

        return $this->noter(true, $e['face'] ?? $e['ips'][0], $message, 'appliquee');
    }

    private function domaine(): string
    {
        $d = strtolower(trim((string) CyberSetting::reseau('portail_domaine', '')));
        if ($d !== '') {
            return $d;
        }

        $id    = (string) CyberSetting::query()->where('cle', 'serveur_id')->value('valeur');
        $court = substr((string) preg_replace('/[^a-z0-9]/i', '', $id), 0, 6) ?: bin2hex(random_bytes(3));

        $d = strtolower('portail-' . $court . '.lan');
        CyberSetting::setReseau('portail_domaine', $d);

        return $d;
    }

    private function etatRecent(): bool
    {
        try {
            $at = CyberSetting::reseau('portail_etat_at');
            return $at && Carbon::parse($at)->diffInSeconds(now(), true) < self::VALIDITE_SECONDES;
        } catch (\Throwable) {
            return false;
        }
    }

    private function enPauseApresEchec(): bool
    {
        try {
            if (CyberSetting::reseau('portail_sync_ok') !== '0') {
                return false;
            }
            $at = CyberSetting::reseau('portail_sync_at');
            return $at && Carbon::parse($at)->diffInSeconds(now(), true) < self::PAUSE_APRES_ECHEC_SECONDES;
        } catch (\Throwable) {
            return false;
        }
    }

    private function noter(bool $ok, ?string $ip, string $message, string $actionOk = 'appliquee'): array
    {
        CyberSetting::setReseau('portail_sync_at', now()->toIso8601String());
        CyberSetting::setReseau('portail_sync_ok', $ok ? '1' : '0');
        CyberSetting::setReseau('portail_sync_message', $ok ? null : mb_substr($message, 0, 250));

        if ($ok) {
            CyberSetting::setReseau('portail_derive_depuis', null);
            if ($ip) {
                CyberSetting::setReseau('portail_ip_synchronisee', $ip);
            }
        } elseif (!CyberSetting::reseau('portail_derive_depuis')) {
            CyberSetting::setReseau('portail_derive_depuis', now()->toIso8601String());
        }

        Cache::forget('mikrotik.statut');
        Cache::forget('wifi_sync_etat_routeur');
        Cache::forget('wifi_sync_derniere_tentative');

        return $this->resultat($ok ? $actionOk : 'echec', $ok, $message);
    }

    private function resultat(string $action, bool $ok, string $message): array
    {
        return ['action' => $action, 'ok' => $ok, 'message' => $message];
    }

    private function messageRouteur(\Throwable $e): string
    {
        $brut = $e->getMessage();

        return match (true) {
            (bool) preg_match('/impossible|timeout|ferm|refused/i', $brut)
                => 'Le routeur ne répond pas sur son port API 8728. Vérifiez l\'adresse configurée dans l\'onglet Réseau.',
            (bool) preg_match('/cannot log in|invalid user|login/i', $brut)
                => 'Le routeur refuse l\'identifiant ou le mot de passe (onglet Réseau, « Accès au routeur »).',
            default => 'Le routeur a refusé la commande : ' . mb_substr($brut, 0, 160),
        };
    }
}