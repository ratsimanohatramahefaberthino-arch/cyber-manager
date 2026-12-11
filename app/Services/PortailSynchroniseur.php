<?php

namespace App\Services;

use App\Models\CyberSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Réconciliation du routeur :
 *  - vérifie le verrou matériel ET l'absence de conflit avec un autre serveur Cyber Manager ;
 *  - n'écrit que l'IP faisant face au routeur lié (jamais les autres cartes) ;
 *  - pousse les vouchers en attente dès que ce serveur est propriétaire actif.
 */
final class PortailSynchroniseur
{
    private const VALIDITE_SECONDES          = 900;
    private const PAUSE_APRES_ECHEC_SECONDES = 60;
    private const PAUSE_CONFLIT_SECONDES     = 300;

    private MikroTikService $mt;

    public function __construct(?MikroTikService $mt = null)
    {
        $this->mt = $mt ?? MikroTikService::depuisBase();
    }

    public function etatDesire(): array
    {
        $port   = CarnetServeur::portHttp();
        $forcee = trim((string) CyberSetting::reseau('portail_ip_serveur'));

        $face = null;
        if ($forcee !== '' && ReseauService::valide($forcee)) {
            $face = $forcee;
        } else {
            try {
                $face = $this->mt->detecterIpLocaleVersRouteur();
            } catch (\Throwable) {
            }
        }

        // Écriture strictement ciblée : uniquement l'IP qui fait face au routeur lié
        $ips   = ($face !== null && ReseauService::valide($face)) ? [$face] : [];
        $bases = $ips !== [] ? ['http://' . $ips[0] . ($port === 80 ? '' : ':' . $port)] : [];

        return [
            'port'    => $port,
            'face'    => $ips[0] ?? null,
            'ips'     => $ips,
            'bases'   => $bases,
            'domaine' => ReseauService::domaineLocal(),
            'url'     => ($bases[0] ?? '') . '/portail',
        ];
    }

    public function reconcilier(bool $force = false): array
    {
        if (!$this->mt->estConfigure()) {
            return $this->resultat('ignore', true, 'Aucun routeur configuré.');
        }

        $verrou = MikroTikService::identiteVerrouillee();
        if (!$verrou['actif']) {
            return $this->resultat('ignore', true, 'Routeur non verrouillé : réconciliation en attente de validation.');
        }

        if (!$force && $this->enConflitServeurRecent()) {
            return $this->resultat('conflit', false, 'Un autre serveur Cyber Manager pilote actuellement ce routeur.');
        }

        if (!$force && $this->enPauseApresEchec()) {
            return $this->resultat('attente', true, 'Nouvel essai dans quelques instants.');
        }

        $e = $this->etatDesire();

        if ($e['bases'] === [] || $e['face'] === null) {
            return $this->noter(false, null, 'Aucune adresse réseau faisant face au routeur lié n\'est joignable.');
        }

        $tag  = MikroTikService::tagServeur();
        $hash = sha1(json_encode([$e['bases'], $e['domaine'], $e['face'], $verrou['serial'], $verrou['software_id'], $tag]));

        if (!$force
            && CyberSetting::reseau('portail_etat_hash') === $hash
            && CyberSetting::reseau('portail_sync_ok') === '1'
            && CyberSetting::reseau('portail_conflit_serveur') !== '1'
            && $this->etatRecent()) {
            return $this->resultat('aucune', true, 'Routeur déjà à jour.');
        }

        try {
            $mt = $force
                ? MikroTikService::depuisBase(['ignorer_conflit_proprietaire' => true])
                : $this->mt;

            $mt->enSession(function (MikroTikService $s) use ($e, $force) {
                $proprio = $s->verifierProprietaireRouteur($force);
                if (!$proprio['ok']) {
                    throw new RuntimeException($proprio['message']);
                }

                $s->assurerBypassServeur();
                $s->synchroniserWalledGarden($e['ips'], (string) $e['port']);
                $s->verifierEtAjusterDhcpDns();
                $s->configurerDnsLocal($e['domaine'], $e['face']);
                $s->installerRedirectionHotspotOuErreur($e['url'], $e['bases']);
                $s->actualiserUrlLoginHotspot();
                $s->viderCacheDns();
            });

            // Règle 4 : Dès que ce serveur est propriétaire actif et que le routeur répond, pousser les vouchers en attente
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

        $message = "Routeur synchronisé sur l'adresse ciblée {$e['face']} (port {$e['port']}, serveur {$tag}).";

        return $this->noter(true, $e['face'], $message, 'appliquee');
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

    private function enConflitServeurRecent(): bool
    {
        try {
            if (CyberSetting::reseau('portail_conflit_serveur') !== '1') {
                return false;
            }
            $at = CyberSetting::reseau('portail_sync_at');

            return $at && Carbon::parse($at)->diffInSeconds(now(), true) < self::PAUSE_CONFLIT_SECONDES;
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
            (bool) preg_match('/conflit de serveurs|verrou d\'identit|non verrouill|autre serveur/i', $brut)
                => mb_substr($brut, 0, 220),
            (bool) preg_match('/impossible|timeout|ferm|refused/i', $brut)
                => 'Le routeur ne répond pas sur son port API 8728. Vérifiez l\'adresse configurée dans l\'onglet Réseau.',
            (bool) preg_match('/cannot log in|invalid user|login/i', $brut)
                => 'Le routeur refuse l\'identifiant ou le mot de passe (onglet Réseau, « Accès au routeur »).',
            default => 'Le routeur a refusé la commande : ' . mb_substr($brut, 0, 160),
        };
    }
}